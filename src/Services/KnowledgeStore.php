<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Throwable;

/**
 * Persistent Knowledge & AI Memory Governance Engine (v2.25.0 — Section 7.8).
 *
 * Stored under `storage/app/librenms-ai/knowledge/` (zero DB migrations).
 * Differentiates 5 explicit memory classes with provenance, expiration/TTL,
 * version history, review status, and team-level permissions:
 *   1. `personal_preference`                — User-private preferences (never promoted globally)
 *   2. `temporary_incident_fact`            — Time-bounded incident facts (auto-expired via TTL)
 *   3. `validated_infrastructure_knowledge` — Engineer-verified infrastructure facts (team/global)
 *   4. `approved_corporate_standard`        — Admin-approved corporate standards (highest prompt weight)
 *   5. `ai_hypothesis`                      — AI-generated hypotheses (default `unverified`; blocked from
 *                                             trusted global injection until verified & promoted by a human)
 */
final class KnowledgeStore
{
    public const CLASS_PERSONAL_PREFERENCE = 'personal_preference';
    public const CLASS_TEMPORARY_INCIDENT = 'temporary_incident_fact';
    public const CLASS_VALIDATED_INFRA = 'validated_infrastructure_knowledge';
    public const CLASS_CORPORATE_STANDARD = 'approved_corporate_standard';
    public const CLASS_AI_HYPOTHESIS = 'ai_hypothesis';

    public const REVIEW_UNVERIFIED = 'unverified';
    public const REVIEW_APPROVED = 'approved';
    public const REVIEW_REJECTED = 'rejected';
    public const REVIEW_EXPIRED = 'expired';

    public const ALL_CLASSES = [
        self::CLASS_PERSONAL_PREFERENCE,
        self::CLASS_TEMPORARY_INCIDENT,
        self::CLASS_VALIDATED_INFRA,
        self::CLASS_CORPORATE_STANDARD,
        self::CLASS_AI_HYPOTHESIS,
    ];

    private const MAX_RULES = 150;
    private const MAX_PATTERNS = 80;
    private const DEFAULT_TEMP_TTL_HOURS = 72;

    private readonly string $baseDir;

    public function __construct(?string $baseDir = null)
    {
        if ($baseDir !== null && $baseDir !== '') {
            $this->baseDir = rtrim($baseDir, '/');
        } elseif (function_exists('storage_path')) {
            $this->baseDir = storage_path('app/librenms-ai/knowledge');
        } else {
            $this->baseDir = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-knowledge';
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listGlobalRules(): array
    {
        return array_values(array_map([self::class, 'normalizeRule'], $this->readJson($this->baseDir.'/global_rules.json')));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listUserRules(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        return array_values(array_map([self::class, 'normalizeRule'], $this->readJson($this->baseDir.'/user_'.$userId.'_rules.json')));
    }

    /**
     * Lists team-scoped rules for a given team slug (e.g. `lan-core`, `noc-eu`).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listTeamRules(string $team): array
    {
        $slug = self::sanitizeTeamSlug($team);
        if ($slug === '') {
            return [];
        }

        return array_values(array_map([self::class, 'normalizeRule'], $this->readJson($this->baseDir.'/team_'.$slug.'_rules.json')));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listGlobalPatterns(): array
    {
        return $this->readJson($this->baseDir.'/global_patterns.json');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listUserPatterns(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        return $this->readJson($this->baseDir.'/user_'.$userId.'_patterns.json');
    }

    /**
     * Adds a governed memory rule with class, provenance, optional TTL, version history,
     * review status, and personal/team/global scope.
     *
     * @param array<string, mixed> $options Optional:
     *   - memory_class: string (one of ALL_CLASSES)
     *   - team: string (required when scope === 'team')
     *   - author_type: 'human'|'ai'
     *   - origin_conversation_id: string
     *   - evidence_tools: array<int, string>
     *   - ttl_hours: int (for temporary_incident_fact)
     *   - expires_at: string (ISO-8601 override)
     *   - review_status: 'unverified'|'approved'|'rejected'
     *   - reviewed_by: string
     * @return array<string, mixed>
     */
    public function addRule(
        string $text,
        string $scope,
        int $userId,
        string $username,
        string $source = 'remember',
        array $options = []
    ): array {
        $clean = substr(trim($text), 0, 800);
        $nowIso = gmdate('c');
        $authorType = strtolower((string) ($options['author_type'] ?? ($source === 'ai_auto' ? 'ai' : 'human')));
        if (! in_array($authorType, ['human', 'ai'], true)) {
            $authorType = 'human';
        }

        // Determine memory class
        $reqClass = strtolower(trim((string) ($options['memory_class'] ?? '')));
        if (! in_array($reqClass, self::ALL_CLASSES, true)) {
            if ($authorType === 'ai') {
                $reqClass = self::CLASS_AI_HYPOTHESIS;
            } elseif ($scope === 'global') {
                $reqClass = self::CLASS_VALIDATED_INFRA;
            } else {
                $reqClass = self::CLASS_PERSONAL_PREFERENCE;
            }
        }

        // Enforce governance guardrails:
        // 1. Personal preferences can NEVER be stored in global scope
        $effScope = in_array($scope, ['global', 'team', 'personal'], true) ? $scope : 'personal';
        if ($reqClass === self::CLASS_PERSONAL_PREFERENCE && $effScope === 'global') {
            $effScope = 'personal';
        }

        // 2. AI hypotheses ALWAYS start unverified unless explicitly human-reviewed
        $reviewStatus = strtolower(trim((string) ($options['review_status'] ?? '')));
        if (! in_array($reviewStatus, [self::REVIEW_UNVERIFIED, self::REVIEW_APPROVED, self::REVIEW_REJECTED], true)) {
            if ($reqClass === self::CLASS_AI_HYPOTHESIS || $authorType === 'ai') {
                $reviewStatus = self::REVIEW_UNVERIFIED;
            } else {
                $reviewStatus = self::REVIEW_APPROVED;
            }
        }

        // 3. An unverified AI hypothesis can NEVER be written as a trusted global fact directly
        if ($reqClass === self::CLASS_AI_HYPOTHESIS && $reviewStatus !== self::REVIEW_APPROVED && $effScope === 'global') {
            $effScope = 'personal';
        }

        // 4. Expiration / TTL handling (temporary_incident_fact always gets an expires_at)
        $expiresAt = isset($options['expires_at']) && is_string($options['expires_at']) && trim($options['expires_at']) !== ''
            ? trim($options['expires_at'])
            : null;
        if ($expiresAt === null && ($reqClass === self::CLASS_TEMPORARY_INCIDENT || ! empty($options['ttl_hours']))) {
            $ttlHours = max(1, min(720, (int) ($options['ttl_hours'] ?? self::DEFAULT_TEMP_TTL_HOURS)));
            $expiresAt = gmdate('c', time() + ($ttlHours * 3600));
        }

        $teamSlug = $effScope === 'team' ? self::sanitizeTeamSlug((string) ($options['team'] ?? '')) : null;
        if ($effScope === 'team' && ($teamSlug === null || $teamSlug === '')) {
            $effScope = 'personal';
            $teamSlug = null;
        }

        $path = $this->resolveRulePath($effScope, $userId, $teamSlug);
        $list = $this->readJson($path);

        // Deduplicate exact matches
        foreach ($list as $existing) {
            if (strtolower(trim((string) ($existing['text'] ?? ''))) === strtolower($clean)) {
                return self::normalizeRule($existing);
            }
        }

        $actor = $username !== '' ? $username : ('user_'.$userId);
        $entry = [
            'id' => 'r_'.bin2hex(random_bytes(6)),
            'text' => $clean,
            'scope' => $effScope,
            'team' => $teamSlug,
            'memory_class' => $reqClass,
            'review_status' => $reviewStatus,
            'reviewed_by' => $reviewStatus === self::REVIEW_APPROVED ? (string) ($options['reviewed_by'] ?? $actor) : null,
            'reviewed_at' => $reviewStatus === self::REVIEW_APPROVED ? $nowIso : null,
            'last_verified_at' => $reviewStatus === self::REVIEW_APPROVED ? (string) ($options['last_verified_at'] ?? $nowIso) : null,
            'expires_at' => $expiresAt,
            'applicability' => [
                'device' => isset($options['device']) ? trim((string) $options['device']) : null,
                'site' => isset($options['site']) ? trim((string) $options['site']) : null,
                'os' => isset($options['os']) ? trim((string) $options['os']) : null,
                'firmware' => isset($options['firmware']) ? trim((string) $options['firmware']) : null,
            ],
            'supporting_evidence' => array_values(array_map('strval', (array) ($options['supporting_evidence'] ?? []))),
            'version' => 1,
            'provenance' => [
                'author_type' => $authorType,
                'source' => $source,
                'origin_conversation_id' => (string) ($options['origin_conversation_id'] ?? ''),
                'evidence_tools' => array_values(array_map('strval', (array) ($options['evidence_tools'] ?? []))),
            ],
            'history' => [
                [
                    'version' => 1,
                    'at' => $nowIso,
                    'by' => $actor,
                    'action' => 'created',
                    'note' => "class={$reqClass}, status={$reviewStatus}",
                ],
            ],
            'source' => $source,
            'created_by' => $actor,
            'created_at' => $nowIso,
        ];

        array_unshift($list, $entry);
        if (count($list) > self::MAX_RULES) {
            $list = array_slice($list, 0, self::MAX_RULES);
        }
        $this->writeJson($path, $list);

        return $entry;
    }

    /**
     * Updates a rule's text, incrementing version and preserving full version history.
     *
     * @return array<string, mixed>|null
     */
    public function updateRule(
        string $ruleId,
        string $newText,
        string $scope,
        int $userId,
        string $username,
        string $note = '',
        ?string $team = null
    ): ?array {
        $path = $this->resolveRulePath($scope, $userId, $team);
        $list = $this->readJson($path);
        $updated = null;

        foreach ($list as $idx => $raw) {
            if (($raw['id'] ?? '') !== $ruleId) {
                continue;
            }
            $r = self::normalizeRule($raw);
            $prevText = (string) $r['text'];
            $r['text'] = substr(trim($newText), 0, 800);
            $r['version'] = ((int) $r['version']) + 1;
            $r['history'][] = [
                'version' => $r['version'],
                'at' => gmdate('c'),
                'by' => $username !== '' ? $username : ('user_'.$userId),
                'action' => 'updated',
                'previous_text' => $prevText,
                'note' => $note,
            ];
            $list[$idx] = $r;
            $updated = $r;
            break;
        }

        if ($updated !== null) {
            $this->writeJson($path, $list);
        }

        return $updated;
    }

    /**
     * Reviews (approves or rejects) a memory rule and optionally upgrades its memory class.
     * Enforces admin-only approval for `approved_corporate_standard`.
     *
     * @return array<string, mixed>|null
     */
    public function reviewRule(
        string $ruleId,
        string $decision,
        string $scope,
        int $userId,
        string $reviewer,
        bool $isAdmin = false,
        ?string $newClass = null,
        string $note = '',
        ?string $team = null
    ): ?array {
        $dec = strtolower(trim($decision));
        if (! in_array($dec, [self::REVIEW_APPROVED, self::REVIEW_REJECTED], true)) {
            return null;
        }
        if ($newClass === self::CLASS_CORPORATE_STANDARD && ! $isAdmin) {
            return null;
        }

        $path = $this->resolveRulePath($scope, $userId, $team);
        $list = $this->readJson($path);
        $updated = null;

        foreach ($list as $idx => $raw) {
            if (($raw['id'] ?? '') !== $ruleId) {
                continue;
            }
            $r = self::normalizeRule($raw);
            $r['review_status'] = $dec;
            $r['reviewed_by'] = $reviewer;
            $r['reviewed_at'] = gmdate('c');
            if ($newClass !== null && in_array($newClass, self::ALL_CLASSES, true)) {
                $r['memory_class'] = $newClass;
            }
            $r['version'] = ((int) $r['version']) + 1;
            $r['history'][] = [
                'version' => $r['version'],
                'at' => gmdate('c'),
                'by' => $reviewer,
                'action' => 'review_'.$dec,
                'note' => $note !== '' ? $note : "class={$r['memory_class']}",
            ];
            $list[$idx] = $r;
            $updated = $r;
            break;
        }

        if ($updated !== null) {
            $this->writeJson($path, $list);
        }

        return $updated;
    }

    /**
     * Explicitly verifies and promotes a personal rule or AI hypothesis into global trusted knowledge.
     * Blocks promoting `personal_preference` to global, and requires admin for `approved_corporate_standard`.
     *
     * @return array<string, mixed>|null
     */
    public function promoteToGlobal(
        string $ruleId,
        int $sourceUserId,
        string $reviewer,
        bool $isAdmin,
        string $targetClass = self::CLASS_VALIDATED_INFRA,
        string $note = ''
    ): ?array {
        if (! in_array($targetClass, [self::CLASS_VALIDATED_INFRA, self::CLASS_CORPORATE_STANDARD], true)) {
            return null;
        }
        if ($targetClass === self::CLASS_CORPORATE_STANDARD && ! $isAdmin) {
            return null;
        }

        $userPath = $this->resolveRulePath('personal', $sourceUserId, null);
        $userList = $this->readJson($userPath);
        $found = null;
        foreach ($userList as $raw) {
            if (($raw['id'] ?? '') === $ruleId) {
                $found = self::normalizeRule($raw);
                break;
            }
        }
        if ($found === null || $found['memory_class'] === self::CLASS_PERSONAL_PREFERENCE) {
            return null;
        }

        $found['scope'] = 'global';
        $found['team'] = null;
        $found['memory_class'] = $targetClass;
        $found['review_status'] = self::REVIEW_APPROVED;
        $found['reviewed_by'] = $reviewer;
        $found['reviewed_at'] = gmdate('c');
        $found['version'] = ((int) $found['version']) + 1;
        $found['history'][] = [
            'version' => $found['version'],
            'at' => gmdate('c'),
            'by' => $reviewer,
            'action' => 'promoted_to_global',
            'note' => $note !== '' ? $note : "Promoted to {$targetClass}",
        ];

        $globalPath = $this->resolveRulePath('global', 0, null);
        $globalList = $this->readJson($globalPath);
        array_unshift($globalList, $found);
        if (count($globalList) > self::MAX_RULES) {
            $globalList = array_slice($globalList, 0, self::MAX_RULES);
        }
        $this->writeJson($globalPath, $globalList);

        return $found;
    }

    /**
     * Prunes expired temporary incident facts from a given scope.
     */
    public function pruneExpired(string $scope = 'global', int $userId = 0, ?string $team = null): int
    {
        $path = $this->resolveRulePath($scope, $userId, $team);
        $list = $this->readJson($path);
        $before = count($list);
        $now = time();
        $kept = array_values(array_filter($list, static fn (array $r): bool => ! self::isExpired($r, $now)));
        $removed = $before - count($kept);
        if ($removed > 0) {
            $this->writeJson($path, $kept);
        }

        return $removed;
    }

    public function deleteRule(string $ruleId, string $scope, int $userId, ?string $team = null): bool
    {
        if ($scope === 'personal' && $userId <= 0) {
            return false;
        }
        $path = $this->resolveRulePath($scope, $userId, $team);
        $list = $this->readJson($path);
        $before = count($list);
        $next = array_values(array_filter($list, static fn (array $r): bool => ($r['id'] ?? '') !== $ruleId));
        if (count($next) === $before) {
            return false;
        }
        $this->writeJson($path, $next);

        return true;
    }

    /**
     * Saves a successful question -> tool-sequence pattern for few-shot retrieval.
     *
     * @param array<int, string> $tools
     * @return array<string, mixed>
     */
    public function addPattern(string $question, array $tools, string $note, string $scope, int $userId, string $username): array
    {
        $cleanQ = substr(trim($question), 0, 400);
        $cleanTools = array_values(array_unique(array_filter(array_map(
            static fn ($t): string => trim((string) $t),
            $tools
        ))));
        $isGlobal = $scope === 'global';
        $path = $isGlobal ? $this->baseDir.'/global_patterns.json' : $this->baseDir.'/user_'.$userId.'_patterns.json';
        $list = $this->readJson($path);

        $entry = [
            'id' => 'p_'.bin2hex(random_bytes(6)),
            'question' => $cleanQ,
            'tools' => array_slice($cleanTools, 0, 10),
            'note' => substr(trim($note), 0, 300),
            'scope' => $isGlobal ? 'global' : 'personal',
            'created_by' => $username !== '' ? $username : ('user_'.$userId),
            'created_at' => gmdate('c'),
        ];

        array_unshift($list, $entry);
        if (count($list) > self::MAX_PATTERNS) {
            $list = array_slice($list, 0, self::MAX_PATTERNS);
        }
        $this->writeJson($path, $list);

        return $entry;
    }

    public function deletePattern(string $patternId, string $scope, int $userId): bool
    {
        $isGlobal = $scope === 'global';
        if (! $isGlobal && $userId <= 0) {
            return false;
        }
        $path = $isGlobal ? $this->baseDir.'/global_patterns.json' : $this->baseDir.'/user_'.$userId.'_patterns.json';
        $list = $this->readJson($path);
        $before = count($list);
        $next = array_values(array_filter($list, static fn (array $p): bool => ($p['id'] ?? '') !== $patternId));
        if (count($next) === $before) {
            return false;
        }
        $this->writeJson($path, $next);

        return true;
    }

    /**
     * Retrieves relevant, non-expired, governance-compliant rules (global + user teams + user's private rules)
     * and top matching few-shot query patterns for injection into the AI system prompt.
     *
     * Governance guarantees:
     *   - Expired `temporary_incident_fact` rules are automatically excluded.
     *   - Rejected rules are excluded.
     *   - Unverified `ai_hypothesis` rules are NEVER injected from global/team scopes;
     *     in personal scope they are explicitly prefixed `[UNVERIFIED AI HYPOTHESIS]`.
     *   - Ranked by class trust weight (`approved_corporate_standard` > `validated_infrastructure_knowledge`
     *     > `temporary_incident_fact` > `personal_preference` > `ai_hypothesis`) + query overlap.
     *
     * @param array<int, string> $teams Optional team slugs the user belongs to
     * @return array{rules: array<int, string>, patterns: array<int, array<string, mixed>>}
     */
    public function matchForQuery(int $userId, string $question, int $maxRules = 15, int $maxPatterns = 3, array $teams = []): array
    {
        $allRules = $this->listGlobalRules();
        foreach ($teams as $t) {
            $allRules = array_merge($allRules, $this->listTeamRules($t));
        }
        $allRules = array_merge($allRules, $this->listUserRules($userId));

        $qTokens = self::tokenize($question);
        $now = time();

        $classWeight = [
            self::CLASS_CORPORATE_STANDARD => 5,
            self::CLASS_VALIDATED_INFRA => 4,
            self::CLASS_TEMPORARY_INCIDENT => 3,
            self::CLASS_PERSONAL_PREFERENCE => 2,
            self::CLASS_AI_HYPOTHESIS => 1,
        ];

        $scoredRules = [];
        foreach ($allRules as $idx => $r) {
            $txt = trim((string) ($r['text'] ?? ''));
            if ($txt === '') {
                continue;
            }
            if (self::isExpired($r, $now)) {
                continue;
            }
            $status = (string) ($r['review_status'] ?? self::REVIEW_APPROVED);
            if ($status === self::REVIEW_REJECTED || $status === self::REVIEW_EXPIRED) {
                continue;
            }
            $cls = (string) ($r['memory_class'] ?? self::CLASS_PERSONAL_PREFERENCE);
            $scope = (string) ($r['scope'] ?? 'personal');

            // Unverified AI hypotheses can NEVER act as global/team trusted facts
            if ($cls === self::CLASS_AI_HYPOTHESIS && $status !== self::REVIEW_APPROVED && $scope !== 'personal') {
                continue;
            }

            $formatted = match ($cls) {
                self::CLASS_CORPORATE_STANDARD => '[APPROVED STANDARD] '.$txt,
                self::CLASS_TEMPORARY_INCIDENT => '[TEMP FACT — expires '.substr((string) ($r['expires_at'] ?? ''), 0, 10).'] '.$txt,
                self::CLASS_AI_HYPOTHESIS => $status === self::REVIEW_APPROVED ? $txt : '[UNVERIFIED AI HYPOTHESIS] '.$txt,
                default => $txt,
            };

            $overlap = self::overlapScore($qTokens, self::tokenize($txt));
            $w = $classWeight[$cls] ?? 1;
            $scoredRules[] = ['score' => ($overlap * 10) + $w, 'idx' => $idx, 'text' => $formatted];
        }
        usort($scoredRules, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($a['idx'] <=> $b['idx']));
        $selectedRules = array_map(
            static fn (array $row): string => $row['text'],
            array_slice($scoredRules, 0, $maxRules)
        );

        // Match top few-shot query patterns with at least 1 meaningful keyword overlap
        $allPatterns = array_merge($this->listGlobalPatterns(), $this->listUserPatterns($userId));
        $scoredPatterns = [];
        foreach ($allPatterns as $idx => $p) {
            $pText = (string) ($p['question'] ?? '').' '.(string) ($p['note'] ?? '');
            $overlap = self::overlapScore($qTokens, self::tokenize($pText));
            if ($overlap >= 1) {
                $scoredPatterns[] = ['score' => $overlap, 'idx' => $idx, 'pattern' => $p];
            }
        }
        usort($scoredPatterns, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($a['idx'] <=> $b['idx']));
        $selectedPatterns = array_map(
            static fn (array $row): array => $row['pattern'],
            array_slice($scoredPatterns, 0, $maxPatterns)
        );

        return [
            'rules' => $selectedRules,
            'patterns' => $selectedPatterns,
        ];
    }

    /**
     * Deterministic, zero-extra-LLM-cost hint detector that analyzes tool execution traces
     * to propose helpful operational rules for human approval.
     *
     * @param array<int, array<string, mixed>> $toolsUsed
     * @return array<int, array{kind: string, text: string}>
     */
    public static function suggestHintsFromTrace(array $toolsUsed): array
    {
        if ($toolsUsed === []) {
            return [];
        }

        $suggestions = [];
        $hadEmptySyslog = false;
        $graylogSuccessDevice = null;

        foreach ($toolsUsed as $t) {
            if (! is_array($t)) {
                continue;
            }
            $name = strtolower((string) ($t['name'] ?? ''));
            $preview = strtolower((string) ($t['preview'] ?? ''));
            $args = is_array($t['arguments'] ?? null) ? $t['arguments'] : [];

            if ($name === 'logs_syslog' && (str_contains($preview, '"count":0') || str_contains($preview, '"logs":[]') || str_contains($preview, '[]'))) {
                $hadEmptySyslog = true;
            }
            if ($name === 'plugin_graylog_device_logs' && empty($t['is_error']) && ! str_contains($preview, '"total":0')) {
                $devLabel = (string) ($args['hostname'] ?? '');
                if ($devLabel === '' && ! empty($args['device_id'])) {
                    $devLabel = 'device_id='.(int) $args['device_id'];
                }
                if ($devLabel !== '') {
                    $graylogSuccessDevice = $devLabel;
                }
            }
        }

        if ($hadEmptySyslog && $graylogSuccessDevice !== null) {
            $suggestions[] = [
                'kind' => 'rule',
                'text' => "For {$graylogSuccessDevice}, logs are stored in Graylog (not LibreNMS native syslog) — query plugin_graylog_device_logs directly.",
            ];
        }

        return $suggestions;
    }

    /**
     * Normalizes legacy flat rule records into the governed 5-class schema.
     *
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function normalizeRule(array $r): array
    {
        $scope = (string) ($r['scope'] ?? 'personal');
        $source = (string) ($r['source'] ?? 'remember');
        $defaultClass = $source === 'ai_auto'
            ? self::CLASS_AI_HYPOTHESIS
            : ($scope === 'global' ? self::CLASS_VALIDATED_INFRA : self::CLASS_PERSONAL_PREFERENCE);
        $cls = (string) ($r['memory_class'] ?? $defaultClass);
        $status = (string) ($r['review_status'] ?? ($cls === self::CLASS_AI_HYPOTHESIS ? self::REVIEW_UNVERIFIED : self::REVIEW_APPROVED));

        if (self::isExpired($r, time())) {
            $status = self::REVIEW_EXPIRED;
        }

        return array_merge([
            'team' => null,
            'memory_class' => $cls,
            'review_status' => $status,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'expires_at' => null,
            'version' => 1,
            'provenance' => [
                'author_type' => $source === 'ai_auto' ? 'ai' : 'human',
                'source' => $source,
                'origin_conversation_id' => '',
                'evidence_tools' => [],
            ],
            'history' => [],
        ], $r, ['review_status' => $status]);
    }

    /** @param array<string, mixed> $r */
    private static function isExpired(array $r, int $now): bool
    {
        $exp = $r['expires_at'] ?? null;
        if (! is_string($exp) || trim($exp) === '') {
            return false;
        }
        $ts = strtotime($exp);

        return $ts !== false && $ts <= $now;
    }

    private static function sanitizeTeamSlug(string $team): string
    {
        $clean = strtolower(preg_replace('/[^a-z0-9_-]+/i', '-', trim($team)) ?? '');

        return trim($clean, '-');
    }

    private function resolveRulePath(string $scope, int $userId, ?string $team): string
    {
        if ($scope === 'global') {
            return $this->baseDir.'/global_rules.json';
        }
        if ($scope === 'team' && $team !== null && $team !== '') {
            return $this->baseDir.'/team_'.self::sanitizeTeamSlug($team).'_rules.json';
        }

        return $this->baseDir.'/user_'.$userId.'_rules.json';
    }

    /**
     * @return array<int, string>
     */
    private static function tokenize(string $text): array
    {
        $words = preg_split('/[^a-z0-9._-]+/i', strtolower($text)) ?: [];
        $stop = ['the', 'and', 'for', 'with', 'from', 'that', 'this', 'are', 'was', 'have', 'has', 'can', 'you', 'what', 'show', 'check', 'get', 'list', 'all'];

        return array_values(array_unique(array_filter(
            $words,
            static fn (string $w): bool => strlen($w) >= 3 && ! in_array($w, $stop, true)
        )));
    }

    /**
     * @param array<int, string> $a
     * @param array<int, string> $b
     */
    private static function overlapScore(array $a, array $b): int
    {
        if ($a === [] || $b === []) {
            return 0;
        }

        return count(array_intersect($a, $b));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readJson(string $path): array
    {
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
     * @param array<int, array<string, mixed>> $rows
     */
    private function writeJson(string $path, array $rows): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $json = json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json !== false) {
            @file_put_contents($path, $json, LOCK_EX);
            @chmod($path, 0640);
        }
    }
}
