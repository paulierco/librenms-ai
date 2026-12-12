<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

/**
 * Evidence-Backed AI Response & Direct Deep-Link Generator (v2.14.0 — Section 5).
 *
 * Extracts direct clickable references from every tool executed during an investigation:
 *   - LibreNMS device & interface pages
 *   - RRD graphs
 *   - Graylog events
 *   - Nautobot objects
 *   - Oxidized config & differences
 *   - SSH read-only command outputs
 *   - Vendor manual pages
 */
final class EvidenceFormatter
{
    /**
     * Builds deduplicated direct evidence links from executed tool traces & pageContext.
     *
     * @param array<int, array<string, mixed>> $toolsUsed
     * @param array<string, mixed> $pageContext
     * @return array<int, array{category: string, label: string, url: string}>
     */
    public static function buildEvidenceLinks(array $toolsUsed, array $pageContext = []): array
    {
        $links = [];
        $seen = [];
        $add = static function (string $category, string $label, string $url) use (&$links, &$seen): void {
            $key = $category.'|'.$url;
            if (isset($seen[$key]) || $url === '') {
                return;
            }
            $seen[$key] = true;
            $links[] = ['category' => $category, 'label' => $label, 'url' => $url];
        };

        $ctxDevId = ! empty($pageContext['device_id']) ? (int) $pageContext['device_id'] : 0;
        $ctxPortId = ! empty($pageContext['port_id']) ? (int) $pageContext['port_id'] : 0;

        foreach ($toolsUsed as $tu) {
            if (! empty($tu['is_error'])) {
                continue;
            }
            $name = strtolower((string) ($tu['name'] ?? ''));
            $args = is_array($tu['arguments'] ?? null) ? $tu['arguments'] : [];
            $devId = ! empty($args['device_id']) ? (int) $args['device_id'] : $ctxDevId;
            $portId = ! empty($args['port_id']) ? (int) $args['port_id'] : $ctxPortId;

            if ($devId > 0) {
                $add('LibreNMS Device', "Device #{$devId}", "/device/device={$devId}/");
            }
            if ($devId > 0 && $portId > 0 && (str_contains($name, 'port') || $name === 'device_ports')) {
                $add('LibreNMS Interface', "Port #{$portId}", "/device/device={$devId}/tab=port/port={$portId}/");
            }
            if ($name === 'port_graph' && $portId > 0) {
                $gType = preg_replace('/[^a-z0-9_]/i', '', (string) ($args['type'] ?? 'port_bits')) ?: 'port_bits';
                $add('RRD Graph', "Port #{$portId} ({$gType})", "/graphs/type={$gType}/id={$portId}/");
            } elseif ($name === 'device_graph' && $devId > 0) {
                $gType = preg_replace('/[^a-z0-9_]/i', '', (string) ($args['type'] ?? 'device_processor')) ?: 'device_processor';
                $add('RRD Graph', "Device #{$devId} ({$gType})", "/graphs/type={$gType}/id={$devId}/");
            }
            if (str_starts_with($name, 'plugin_graylog')) {
                $url = $devId > 0 ? "/device/device={$devId}/tab=logs/section=graylog/" : '/plugin/Graylog';
                $add('Graylog Events', $devId > 0 ? "Graylog (Device #{$devId})" : 'Graylog Logs', $url);
            }
            if (str_starts_with($name, 'plugin_nautobot')) {
                $url = $devId > 0 ? "/device/device={$devId}/tab=nautobot/" : '/plugin/Nautobot';
                $add('Nautobot', $devId > 0 ? "Nautobot Object (Device #{$devId})" : 'Nautobot SoT', $url);
            }
            if (str_starts_with($name, 'oxidized_') && $devId > 0) {
                $add('Oxidized Config', "Oxidized Config / Diff (Device #{$devId})", "/device/device={$devId}/tab=showconfig/");
            }
            if ($name === 'device_ssh_show' && ! empty($args['command'])) {
                $cmd = substr(trim((string) $args['command']), 0, 60);
                $url = $devId > 0 ? "/device/device={$devId}/" : '#ssh-output';
                $add('SSH Output', "CLI: `{$cmd}`", $url);
            }
            if ($name === 'knowledge_search_manuals' && ! empty($args['query'])) {
                $q = substr(trim((string) $args['query']), 0, 50);
                $add('Vendor Manuals', "Manual Search: \"{$q}\"", '/plugin/ai/settings#manuals');
            }
        }

        return array_slice($links, 0, 12);
    }

    public const CONFIDENCE_HIGH = 'High';
    public const CONFIDENCE_MEDIUM = 'Medium';
    public const CONFIDENCE_LOW = 'Low';
    public const CONFIDENCE_INCONCLUSIVE = 'Inconclusive';

    /**
     * Returns the mandatory evidence-discipline instructions injected into the system prompt.
     * Ensures every important diagnostic conclusion strictly separates observed facts from
     * hypotheses and NEVER manufactures certainty when evidence is incomplete.
     */
    public static function buildEvidenceContractPrompt(): string
    {
        return <<<'CONTRACT'
Evidence Discipline & Conclusion Format (MANDATORY for diagnostic conclusions):
- Strictly separate verified **Observed facts** (directly returned by tools) from **Hypotheses** (inferred causes).
- NEVER manufacture certainty or force a single root cause when data is missing, truncated, or ambiguous. If evidence is insufficient, explicitly set Confidence to `Low` or `Inconclusive` and state what evidence is missing.
- For every major diagnostic conclusion, present a structured summary table with these exact 7 rows:

| Category | Result |
|---|---|
| Observed fact | Direct metric/state verified in tool output |
| Supporting observation | Corroborating signal(s) from another tool or counter |
| Hypothesis | Most likely explanation (explicitly labeled as a hypothesis, not a proven fact unless directly confirmed) |
| Confidence | High / Medium / Low / Inconclusive |
| Missing evidence | Telemetry, logs, queue stats, or config not yet available |
| Alternative explanation | Plausible competing cause that could produce the same symptoms |
| Recommended next step | Concrete, minimal read-only verification step for the engineer |
CONTRACT;
    }

    /**
     * Deterministically renders a 7-row Markdown conclusion table from structured fields.
     * Automatically caps confidence at `Inconclusive` / `Low` if no observed fact is supplied
     * so certainty is never manufactured without evidence.
     *
     * @param array{
     *   observed_fact?: string,
     *   supporting_observation?: string,
     *   hypothesis?: string,
     *   confidence?: string,
     *   missing_evidence?: string,
     *   alternative_explanation?: string,
     *   recommended_next_step?: string
     * } $conclusion
     */
    public static function renderConclusionTable(array $conclusion): string
    {
        $observed = trim((string) ($conclusion['observed_fact'] ?? ''));
        $supporting = trim((string) ($conclusion['supporting_observation'] ?? ''));
        $hypothesis = trim((string) ($conclusion['hypothesis'] ?? ''));
        $missing = trim((string) ($conclusion['missing_evidence'] ?? ''));
        $alternative = trim((string) ($conclusion['alternative_explanation'] ?? ''));
        $nextStep = trim((string) ($conclusion['recommended_next_step'] ?? ''));

        $rawConf = strtolower(trim((string) ($conclusion['confidence'] ?? '')));
        $confidence = match ($rawConf) {
            'high' => self::CONFIDENCE_HIGH,
            'medium' => self::CONFIDENCE_MEDIUM,
            'low' => self::CONFIDENCE_LOW,
            default => self::CONFIDENCE_INCONCLUSIVE,
        };

        // Guardrail: never allow High/Medium confidence when no observed fact exists
        if ($observed === '') {
            $observed = 'None verified from available telemetry';
            if ($confidence === self::CONFIDENCE_HIGH || $confidence === self::CONFIDENCE_MEDIUM) {
                $confidence = self::CONFIDENCE_INCONCLUSIVE;
            }
        }
        // Guardrail: downgrade High -> Medium when no supporting observation corroborates the hypothesis
        if ($supporting === '' && $confidence === self::CONFIDENCE_HIGH) {
            $confidence = self::CONFIDENCE_MEDIUM;
        }

        $esc = static fn (string $v): string => str_replace(["\r", "\n", '|'], [' ', ' ', '\\|'], $v !== '' ? $v : 'Not available');

        return implode("\n", [
            '| Category | Result |',
            '|---|---|',
            '| Observed fact | '.$esc($observed).' |',
            '| Supporting observation | '.$esc($supporting !== '' ? $supporting : 'None corroborated yet').' |',
            '| Hypothesis | '.$esc($hypothesis !== '' ? $hypothesis : 'Undetermined — insufficient evidence').' |',
            '| Confidence | '.$confidence.' |',
            '| Missing evidence | '.$esc($missing !== '' ? $missing : 'None noted').' |',
            '| Alternative explanation | '.$esc($alternative !== '' ? $alternative : 'None identified').' |',
            '| Recommended next step | '.$esc($nextStep !== '' ? $nextStep : 'Collect missing telemetry before acting').' |',
        ]);
    }

    /**
     * Evaluates whether an LLM response properly separates observed facts from hypotheses
     * and acknowledges missing evidence instead of manufacturing certainty.
     *
     * @return array{has_observed_facts: bool, has_hypothesis_separation: bool, has_missing_evidence: bool, has_alternative: bool, has_confidence: bool, compliant: bool}
     */
    public static function assessConclusionQuality(string $reply): array
    {
        $r = strtolower($reply);
        $hasObserved = preg_match('/\b(observed\s+fact|confirmed\s+evidence|supporting\s+observation)\b/', $r) === 1;
        $hasHyp = preg_match('/\b(hypothesis|hypotheses|probable\s+cause|candidate\s+cause)\b/', $r) === 1;
        $hasMissing = preg_match('/\b(missing\s+evidence|missing\s*\/\s*unavailable|insufficient\s+evidence|not\s+available)\b/', $r) === 1;
        $hasAlt = preg_match('/\b(alternative\s+explanation|competing\s+cause|could\s+also\s+be)\b/', $r) === 1;
        $hasConf = preg_match('/\bconfidence\b.*?\b(high|medium|low|inconclusive)\b/s', $r) === 1;

        return [
            'has_observed_facts' => $hasObserved,
            'has_hypothesis_separation' => $hasHyp,
            'has_missing_evidence' => $hasMissing,
            'has_alternative' => $hasAlt,
            'has_confidence' => $hasConf,
            'compliant' => $hasObserved && $hasHyp && $hasConf,
        ];
    }

    /**
     * Renders a compact Markdown "Direct Evidence Links" footer block.
     *
     * @param array<int, array{category: string, label: string, url: string}> $links
     */
    public static function renderLinksMarkdown(array $links): string
    {
        if ($links === []) {
            return '';
        }

        $items = [];
        foreach ($links as $lnk) {
            $items[] = sprintf('[%s: %s](%s)', $lnk['category'], $lnk['label'], $lnk['url']);
        }

        return "\n\n---\n**Direct Evidence Links:** ".implode(' · ', $items);
    }
}
