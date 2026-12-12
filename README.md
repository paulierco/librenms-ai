# LibreNMS AI

A native LibreNMS v2 Composer plugin (`community/librenms-ai`) bringing **autonomous AIOps, NOC troubleshooting, security auditing, and knowledge management** directly inside LibreNMS — powered by **59 native PHP/DB tools** (incl. NAC, Oxidized diffs & fleet config-drift auditing, blast radius, alert storm correlation, and inline RRD graphs), optional **`mhajder/librenms-mcp`** backup, **auto-discovered plugin bridges** (Graylog, Nautobot, Akvorado Flow, Semaphore), **Vendor PDF Manual Library (SQLite FTS5)**, **Autonomous AI Memories**, **Editable NOC Skills & Personas**, **Scheduled Custom AI Automations**, **Web Search (with Proxy)**, **Read-Only Live SSH CLI Runner**, and **multi-provider LLM support** (OpenAI, Ollama, vLLM, Anthropic Claude, Google Gemini, OpenRouter) — with **zero DB migrations**, **zero extra sidecar containers**, and **zero modifications to LibreNMS core**.

![LibreNMS AI — Top-Bar AI Button & Slide-Over Drawer](docs/screenshots/01-navbar-drawer.jpg)

## Screenshots

### Full Workspace — Web Search + Indexed Vendor Manuals + Active Alerts
![LibreNMS AI — Full Workspace](docs/screenshots/02-full-workspace.jpg)

### Tabbed Admin Settings
| Connections & LLM | Agent, Bridges, Web Search & SSH |
|---|---|
| ![Connections & LLM](docs/screenshots/03-settings-connections.jpg) | ![Agent & Security](docs/screenshots/04-settings-agent-security.jpg) |

| Models & Runbooks | Proactive Digest |
|---|---|
| ![Models & Runbooks](docs/screenshots/05-settings-models-runbooks.png) | ![Proactive Digest](docs/screenshots/06-settings-proactive-digest.png) |

### Token Usage & Learned Knowledge Base
![Usage & Knowledge](docs/screenshots/07-settings-usage-knowledge.png)

---

## Complete Feature List

### 1. Embedded UI Surfaces
- **Top-Bar `AI` Button & Slide-Over Drawer:** Context-aware sparkle **AI** button next to `Alerts` on every LibreNMS page (auto-detects `device_id`, `port_id`, or `alert_id` from the URL), toggleable from anywhere via **`Alt+A`** or **`Ctrl+Shift+K`**.
- **Full-Page AI Workspace (`/plugin/ai`):** **3 Investigation Modes** (⚡ **Quick Ask**, 🔍 **Investigate**, 🧠 **Deep Analysis**), **Cancel** active investigation (`AbortController`), **Compare 2 Devices/Ports**, **Export Raw Evidence (`.json`)**, **Regenerate Explanation** without repeating data collection, **Source Freshness & Execution Time** badges, shared front-end JS partial (`partials/ai-shared-js.blade.php`), live RBAC-scoped **Active Alerts** sidebar, per-user private **Chat History** (search, pin, delete), **Auto Feed** inbox (`ai:watch`, `ai:digest` & scheduled jobs), **💡 Memories** manager, **My Prefs**, **AI Persona** & **Model Profile** selectors, **`@device`** hostname autocomplete, file/PDF attachments, clickable **Follow-Up Chips**, **Mermaid.js** topology diagrams, compact click-to-zoom **inline RRD graphs**, downloadable code-block scripts (`.yml`/`.sh`/`.cfg`), and progressive streaming replies.
- **Native Device AI Tab (`/device/{id}/ai`):** 1-click **Diagnose**, **Timeline**, **Topology Map**, **Upgrade Check**, **Save to Notes** (appends timestamped RCA to LibreNMS `devices.notes`), and full **Copy / PDF / `.md` / Save Pattern / Remember / Share / 👍 / 👎** action bar.
- **Native Port-Page AI Tab:** Port-focused AI troubleshooting right on any interface page with inline `port_bits`/`port_errors` RRD graphs and **Copy / PDF / `.md`** export.
- **Proactive Network Health Dashboard (`/plugin/ai/health-dashboard`):** Unified live NOC dashboard surfacing **6 Proactive LAN Health KPIs** (Degrading optical links, Configuration drift, Suspected network loops, Unstable NAC ports, Aging hardware, Correlated `INC-AI` incidents), prioritized 1-click **Recommended Investigations**, **Autonomous Investigations & PIR Feed**, and **Scheduled Scans**.
- **Native Dashboard Widget:** Click **Add Widgets → LibreNMS AI Assistant** on any LibreNMS Dashboard for 1-click Morning Briefings, Alert Correlation, Self-Health checks, and Quick Ask.

### 2. Native Direct Engine (59 Tools) + Investigation Orchestrator + Parallel Execution + Dynamic Discovery
Separates deterministic PHP calculations (topology traversal, counter deltas, optical regression, authorization, and filtering) from LLM reasoning via the built-in **Investigation Orchestrator** (`User question -> Orchestrator -> Permission validation -> Native/Plugin/MCP -> Structured Evidence Bundle -> LLM reasoning`), with **bounded-concurrency parallel tool execution & transient retry**, **automatic model routing** (`fast` / `long_context` / `strong_reasoning`), **category-first dynamic tool discovery** (`discover_tools`), **evidence-backed responses with direct deep-links** (Device, Port, RRD Graph, Graylog, Nautobot, Oxidized, SSH, Vendor Manuals), and **background investigation queues** (`php artisan ai:run-investigations`). Runs in **Native Direct + MCP Backup** (default), **Native Direct Only** (100% standalone, no MCP container needed), or **MCP Only** mode:
- **Core Inventory & L2/L3:** `devices_list`, `device_get`, `device_ports`, `port_get`, `ports_search`, `alerts_get`, `alert_get_by_id`, `alert_rules_list`, `logs_eventlog`, `logs_syslog`, `logs_alertlog`, `sensors_list`, `bgp_list`, `ospf_list`, `links_list`, `fdb_search`, `arp_search`, `vlans_list`, `nac_list` (`ports_nac`), `client_locate` (1-query IP/MAC/802.1X endpoint locator separating edge access ports from LLDP/CDP uplinks), `lan_path_trace` (deterministic PHP L2/L3 forwarding-path tracer verifying VLAN membership, tagged/untagged consistency, LACP members, STP state, errors/discards, SFP dBm, MAC movement, L3 routing & Nautobot cables with auto-generated Mermaid diagram), `endpoint_diagnose` (7-point NAC/DHCP/ARP/FDB endpoint troubleshooter), `port_deep_diagnose` (10-category delta-focused port diagnostics), `aos_vc_diagnose` (Alcatel-Lucent AOS6/AOS8 Virtual Chassis, VFL, firmware & PSU/fan diagnostics), `vlan_consistency_audit` (inter-switch trunk VLAN & OT-leak auditor), `storm_loop_investigate` (broadcast storm & loop initiating-port ranker), `optical_predictive_analysis` (predictive optical transceiver analyzer: OLS RRD degradation slope & days-to-threshold forecast, intermittent fluctuations, bidirectional LLDP/CDP fiber-link TX/RX asymmetry, temperature & CRC error correlation), `change_snapshot_capture`, `change_snapshot_compare`, `change_snapshot_list` (Semaphore-integrated 8-domain pre-change & post-change validation with deterministic PASS/WARNING/FAIL regression detection), `incident_sync_and_list`, `incident_get`, `incident_link_ticket`, `incident_shift_handover`, `incident_find_similar` (Persistent AI Incident Investigation Engine: consolidated `INC-AI-XXXX` incident IDs, alert deduplication, automatic updates, maintenance-window awareness, ServiceNow association, recovery detection with auto-generated Post-Incident Reports, recurring incident tracking, similar-incident search & shift handover reports), `site_health_audit`, `stp_topology_audit`, `lacp_consistency_audit`, `mac_flapping_audit`, `poe_fleet_audit` (deterministic runbook diagnostic engines), `device_outages`, `device_availability`.
- **Oxidized Config & Change Tracking:** `oxidized_list`, `oxidized_config_get`, `oxidized_config_search`, `oxidized_versions`, `oxidized_diff`, `oxidized_fleet_drift` (multi-device Golden Baseline config-drift auditor).
- **Inline LibreNMS RRD Graphs:** `device_graph`, `port_graph`, `sensor_graph` (rendered side-by-side at the top of replies with click-to-zoom).
- **AIOps & Security Engines:**
  - `correlate_active_alerts` — Alert storm root-cause correlator (clusters active alerts by location, LLDP/CDP topology, and time window).
  - `blast_radius` — Multi-hop LLDP/CDP downstream impact & dependency quantifier.
  - `alert_noise_audit` — Alert fatigue & noisy rule/device auditor.
  - `alert_rule_coverage_gap` — Unmonitored blind-spot detector (BGP, SFP DDM optics, port errors, storage, memory) + ready-to-import LibreNMS SQL conditions.
  - `change_impact_correlation` — Correlates recent reboots, OS/firmware upgrades, and config events against subsequent alert bursts.
  - `log_pattern_cluster` — Normalizes and clusters noisy syslog/eventlog floods into unique templates.
  - `fleet_capacity_scan` — Preventive storage, mempool, interface saturation, and optical DDM margin scanner.
  - `fleet_security_scan` — Audits SNMPv1/v2c vs SNMPv3 exposure, firmware/OS version matrix for CVE matching, NAC posture, and security/DoS syslog talkers.
- **Standardized Plugin Bridges (Contract v2.0) & Self-Diagnostics:** Live bridges for **Graylog** (Logs), **Nautobot** (Topology & Source of Truth), **Akvorado Flow** (Traffic), **Semaphore** (Changes & Ansible), **MTR** (Network Paths & SLA), and **WebSSH** (Live CLI & Audit Sessions) — all standardized via `PluginBridgeContract` v2.0 (bridge version & capabilities, explicit input/output schemas, RBAC permissions, read/write classification, connection health & latency, data freshness, per-bridge timeouts, pagination, and UTF-8/JSON-safe result-size limits), plus **Dynamic Auto-Discovery** for any future plugin implementing `Services\AiToolBridge`, and admin-only LibreNMS **Self-Diagnostics** (poller health, MySQL slow queries/locks, disk/update status).

### 3. Autonomous AI Memories, Editable NOC Skills & Editable Personas
- **Autonomous AI Memories (`memory_save` & `memory_list`):** Tell the AI naturally in chat (*"Remember that port 1/1/7 on switch0-7 is a telemetry sink"* or *"Remember for the whole team that our primary WAN is ISP-A-DIA-0001"*) to persist Personal or Global Team Memories (admin-only), tagged `AI-saved` vs `Manual`, with global + per-user enable/disable toggles and live search in **💡 Memories**.
- **Editable NOC Skills Library (`skills_list` & `skill_get`):** Ships 5 starter NOC SOPs (`aos8-virtual-chassis-triage`, `bgp-session-flap-investigation`, `nac-8021x-client-troubleshooting`, `failing-sfp-optic-triage`, `aos-to-hpe-huawei-migration`) automatically injected when query keywords match. Every skill can be edited, toggled, or deleted in **Settings → Models & Runbooks** (with a **Restore Starters** button).
- **Editable AI Agent Personas:** Ships 4 starter roles (`NOC Generalist`, `Security Analyst`, `Switch & AOS8 Specialist`, `Migration & Ansible Architect`) — rename, edit instructions, bind a preferred LLM model profile, add custom personas, or delete/restore starters in **Settings → Models & Runbooks**.
- **Global Knowledge & Vendor Manual Library (`knowledge_search_manuals`):** Hybrid keyword (SQLite FTS5/BM25) + local semantic embedding search (Ollama/OpenAI + Reciprocal Rank Fusion) with metadata-aware reranking, OCR fallback for scanned PDFs (`pdftoppm` + `tesseract`), internal **PDF, DOCX, Markdown & HTML** support, rich network metadata (`vendor`, `os`, `platform`, `firmware`, `status`, `version` with auto-superseding, SHA-256 duplicate detection), role-based access controls for sensitive docs, exact `filename (p. N)` page citations, and separated 4-tier knowledge trust hierarchy (**Company Standards** > **OS/Firmware-matched Vendor Docs** > **Historical Incidents** > **Personal Memories**).
- **50+ Deterministic Slash Runbooks + Custom Runbooks:** `/site-health`, `/port-diagnose`, `/endpoint-diagnose`, `/vlan-audit`, `/stp-audit`, `/lacp-audit`, `/optics-health`, `/optics-predict`, `/broadcast-storm`, `/storm-loop`, `/mac-flapping`, `/vc-health`, `/aos-diagnose`, `/poe-audit`, `/pre-change`, `/post-change`, `/change-validate`, `/poller-health`, `/find-similar`, `/evidence`, `/lan-trace`, `/incidents`, `/incident-handover`, `/incident-correlate`, `/digest`, `/health`, `/morning`, `/handover`, `/correlate`, `/recommend-alerts`, `/regression-check`, `/drift-audit`, `/locate`, `/audit`, `/trace`, `/timeline`, `/capacity`, `/postmortem`, `/alert-audit`, `/changes`, `/blast-radius`, `/security-audit`, `/maintenance`, `/playbook`, `/compliance`, `/compare`, `/upgrade-check`, `/migrate`, `/topology`, `/rule`.

### 4. Autonomous Operations, CLI, Ticketing, ChatOps & Collaboration
- **CLI Commands:**
  - `php artisan ai:ask "<question>"` — Interactive terminal AIOps assistant (`--device=`, `--persona=`, `--model=`, `--json`).
  - `php artisan ai:watch` — Autonomous alert watcher (cron every 5 min) that auto-triages new alerts, records them in the **Auto Feed** inbox, and posts root-cause cards to Slack/Teams/Telegram/Webhook.
  - `php artisan ai:run-schedules` — Evaluates admin-defined **Scheduled Custom AI Automations** (5-field cron expressions in Settings → Proactive Digest).
  - `php artisan ai:run-investigations` — Processes queued/interrupted **Background Investigations** in priority order (`live_incident > normal > scheduled_report`).
  - `php artisan ai:triage-alert <alert_id>` — On-demand single-alert deep triage to webhook.
  - `php artisan ai:digest` — Scheduled 24h NOC briefing to Slack/Teams/Telegram/Webhook (`--dry-run` supported).
  - `php artisan ai:security-report` — Weekly Security & Capacity Scorecard CLI (`--send` to webhook).
  - `php artisan ai:index-manuals <path>` — Bulk PDF/TXT/MD vendor manual indexer.
- **1-Click Incident Ticketing:** Create pre-filled incident tickets directly from any AI answer in **Jira**, **ServiceNow**, **GLPI**, or a generic **Webhook**.
- **Two-Way ChatOps Webhook (`POST /plugin/ai/chatops/webhook`):** Query LibreNMS AI from Slack, Telegram, or custom bots (token-authenticated, strictly read-only).
- **Shareable Team Investigation Snapshots:** Click **Share** on any AI reply to generate a read-only internal link (`/plugin/ai/shared/{id}`) preserving the prompt, RCA, RRD graphs, and tool trace (with Print/PDF and creator/admin revoke).
- **AI Answer Feedback (👍 / 👎), Quality Analytics & JSON Backup/Restore:** Rate answers from any UI surface with optional notes, track helpfulness % and estimated USD spend, and export/import all Skills, Personas, Schedules, Memories, and Runbooks as a single JSON backup in **Settings → Usage & Knowledge**.

### 5. Opt-In Live Diagnostics, Web Search, Live SSH & Security Guardrails
- **Live Reachability Tools (`net_ping`, `net_traceroute`, `net_dns_lookup`):** Opt-in, zero-shell-interpolation live ICMP ping, traceroute/`mtr`, and DNS lookups from the LibreNMS server with device RBAC enforcement.
- **Web Search + HTTP/HTTPS/SOCKS5 Proxy (`web_search`):** Supports DuckDuckGo, SearXNG (with automatic HTML fallback), Brave, and Tavily — with optional proxy forwarding for LLM traffic.
- **Read-Only Live SSH CLI Runner (`device_ssh_show`):** Uses LibreNMS's bundled `phpseclib3` with a strict read-only `show`/`display` allowlist, encrypted credentials, Require-Approval or Auto-Run mode, RBAC, and Eventlog audit logging.
- **Corporate Security & Cost Controls (`SecurityGuardService`):** Strictly Read-Only by default with **4-tier action separation** (`network_read`, `app_write`, `external_ticket`, `network_change`), **Local-LLM-Only enforcement**, **explicit corporate proxy policies**, **per-tool RBAC & MCP tool allowlists**, **automatic credential/secret redaction**, **prompt-injection neutralization**, **web search DLP sanitization** (strips RFC1918 IPs, internal hostnames, MACs & secrets before external search), **site-specific SSH credential profiles & hourly command quotas**, **per-device RBAC on shared investigations**, **audit retention pruning**, per-user daily token/request budget limits, and all API keys/tokens encrypted at rest in `plugins.settings`.
- **Enterprise 10,000+ Device Performance & Pluggable Storage (`EnterpriseDbGuard` & `PluginStorageDriver`):** Enforces per-session SQL query timeouts (`max_execution_time` / `max_statement_time`), optional read-replica routing, cached `Schema::hasTable()` discovery, bounded historical log lookbacks, fleet pagination (`limit` + `offset`), query/inventory TTL caching, smart Oxidized switch config section excerpting, SQL telemetry monitoring, global simultaneous background job caps, and pluggable storage drivers (**JSON** for small installs, transactional **SQLite WAL** for single-node, shared **MySQL** for multi-node enterprise, and **Redis** for queues/locks/caching).

---

## Prerequisites

1. **LibreNMS 26.x+** with Composer plugins enabled and **PHP 8.2+** (with `curl` and `pdo_sqlite` extensions).
2. An LLM endpoint/key of your choice (OpenAI, Anthropic, Google Gemini, OpenRouter, or a local Ollama / vLLM server).
3. **Optional:** A running **`mhajder/librenms-mcp`** instance (`MCP_TRANSPORT=http`) if you want MCP backup or extra MCP tools. *(Not required in Native Direct Only mode.)*
4. **Optional (Recommended for PDF Manuals & Attachments):** Install `poppler-utils` (`pdftotext`) and `php-sqlite3` for instant FTS5 search with exact page numbers:
   ```bash
   sudo apt install php-sqlite3 poppler-utils
   ```
   *(If not installed, `librenms-ai` automatically falls back to built-in pure-PHP PDF extraction and JSON search.)*

### Example `librenms-mcp` Docker Compose (Optional Backup)

```yaml
services:
  librenms-mcp:
    image: ghcr.io/mhajder/librenms-mcp:latest
    container_name: librenms-mcp
    restart: unless-stopped
    ports:
      - "8220:8000"
    environment:
      LIBRENMS_URL: "https://librenms.example.com"
      LIBRENMS_TOKEN: "${LIBRENMS_TOKEN}"
      LIBRENMS_VERIFY_SSL: "true"
      LIBRENMS_TIMEOUT: "30"
      MCP_TRANSPORT: "http"
      MCP_HTTP_HOST: "0.0.0.0"
      MCP_HTTP_PORT: "8000"
      MCP_HTTP_BEARER_TOKEN: "${MCP_HTTP_BEARER_TOKEN}"
      READ_ONLY_MODE: "true"
      RATE_LIMIT_ENABLED: "true"
      RATE_LIMIT_MAX_REQUESTS: "100"
      RATE_LIMIT_WINDOW_MINUTES: "1"
```

---

## Installation

Run as the `librenms` user from `/opt/librenms`:

```bash
composer config --global repositories.librenms-ai '{"type":"vcs","url":"https://github.com/paulierco/librenms-ai.git","no-api":true}'
./lnms plugin:add community/librenms-ai 2.30.1 && php artisan config:clear && php artisan view:clear && php artisan route:clear
php artisan config:clear && php artisan view:clear && php artisan route:clear
```

### Enable & Configure in the LibreNMS UI

1. In LibreNMS, go to **Overview → Plugins → Plugin Admin** and enable **ai**.
2. Refresh the page and open **Overview → Plugins → LibreNMS AI — Settings** (or `/plugin/ai/settings`).
3. Under **Connections & LLM → 1. LibreNMS Data Backend & MCP Connector**:
   - Choose **Native Direct + MCP Backup (Recommended)** (runs all 59 native LibreNMS/Oxidized/AIOps tools directly in PHP with ~5ms latency, using `librenms-mcp` as backup if configured) or **Native Direct Only** (100% standalone).
4. Under **2. LLM Provider**:
   - Pick a quick preset (**OpenAI**, **Ollama**, **Anthropic Claude**, **Google Gemini**, **OpenRouter**) or enter a custom OpenAI-compatible Base URL.
   - Enter your API key (optional for local Ollama), choose a model (use **Fetch**), and click **Test LLM Connection**.
5. Click **Save Settings**.
6. Click the **AI** button next to **Alerts** in the top navbar, open **Overview → Plugins → LibreNMS AI**, or visit any Device/Port **AI** tab.

---

## Indexing Global Vendor Manuals & Release Notes

```bash
cd /opt/librenms
# Bulk index all PDF/TXT/MD files in a folder (skips already-indexed files):
php artisan ai:index-manuals /tmp/manuals

# Index a single manual or specify a vendor tag:
php artisan ai:index-manuals /tmp/manuals/aos8 --vendor=aos8

# Force re-indexing:
php artisan ai:index-manuals /tmp/manuals --force
```

You can also upload PDFs, scan a local folder, or run a live **Test Manual Search** directly in **Settings → Vendor Manuals**.

---

## Autonomous Operations Cron Examples

```cron
# Evaluate Scheduled Custom AI Automations every minute
* * * * * librenms cd /opt/librenms && php artisan ai:run-schedules

# Autonomous Alert Watcher (auto-triage new alerts every 5 minutes)
*/5 * * * * librenms cd /opt/librenms && php artisan ai:watch

# Daily 07:30 Morning NOC Briefing to Slack/Teams/Telegram
30 7 * * * librenms cd /opt/librenms && php artisan ai:digest

# Weekly Monday 08:00 Security & Capacity Scorecard
0 8 * * 1 librenms cd /opt/librenms && php artisan ai:security-report --send
```

---

## Updating

Run as the `librenms` user from `/opt/librenms`:

```bash
./lnms plugin:add community/librenms-ai <version>
php artisan config:clear && php artisan view:clear && php artisan route:clear
```

## Uninstalling

```bash
./lnms plugin:remove community/librenms-ai
php artisan config:clear && php artisan view:clear && php artisan route:clear
```

---

## Optional `.env` Fallback

In-browser settings at `/plugin/ai/settings` always take precedence. If you prefer environment defaults:

```dotenv
AI_PLUGIN_MCP_URL=http://192.168.x.x:8220/mcp
AI_PLUGIN_MCP_BEARER_TOKEN=<your-mcp-bearer-token>
AI_PLUGIN_MCP_VERIFY_SSL=true
AI_PLUGIN_MCP_TIMEOUT=30

AI_PLUGIN_LLM_PROVIDER=openai_compatible   # openai_compatible | anthropic | gemini
AI_PLUGIN_LLM_BASE_URL=https://api.openai.com/v1
AI_PLUGIN_LLM_API_KEY=<your-llm-api-key>
AI_PLUGIN_LLM_MODEL=gpt-4o-mini
AI_PLUGIN_LLM_VERIFY_SSL=true
AI_PLUGIN_LLM_TIMEOUT=90

AI_PLUGIN_MAX_TOOL_STEPS=8
AI_PLUGIN_MAX_TOOL_CHARS=14000
AI_PLUGIN_TOOL_FILTER_MODE=smart           # smart | all
AI_PLUGIN_NAVBAR_BUTTON=true
```

---

## Development, Tests & Local LLM Benchmarks

```bash
find src config routes tests -name '*.php' -exec php -l {} +
php -d zend.assertions=1 -d assert.exception=1 tests/unit.php
php -d zend.assertions=1 -d assert.exception=1 tests/security-and-concurrency.php
php -d zend.assertions=1 -d assert.exception=1 tests/protocol-and-scale.php
php -d zend.assertions=1 -d assert.exception=1 tests/browser-ui-regression.php
php -d zend.assertions=1 -d assert.exception=1 tests/llm-benchmark.php
php -d zend.assertions=1 -d assert.exception=1 tests/blade-compile.php

# Benchmark any local Ollama / vLLM / Mac Studio model against the 8 network incident scenarios:
php tests/llm-benchmark.php --live --base-url=http://127.0.0.1:11434/v1 --model=qwen2.5:14b
```
