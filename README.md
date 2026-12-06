# LibreNMS AI

A native LibreNMS plugin with **direct PHP/DB LibreNMS access (27 core tools incl. NAC & inline RRD graphs)**, optional **`mhajder/librenms-mcp`** backup, **auto-discovered plugin bridges** (Graylog, Nautobot, Akvorado Flow, Semaphore), **Vendor PDF Manual Library**, **Web Search (with Proxy)**, **Read-Only Live SSH CLI Runner**, and **multi-provider LLM support** (OpenAI, Ollama, vLLM, Anthropic Claude, Google Gemini, OpenRouter) — with **zero extra sidecar containers** and **zero modifications to LibreNMS core**.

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

## Features

- **Top-Bar `AI` Button Next to `Alerts` + Slide-Over Chat Drawer:** Click the sparkle **AI** icon on any LibreNMS page to open a context-aware troubleshooting drawer (automatically detects `device_id`, `port_id`, or `alert_id` from the current URL).
- **Full-Page LibreNMS AI Workspace (`Overview → Plugins → LibreNMS AI`):**
  - Live **Active Alerts** sidebar (scoped to the viewer's authorized LibreNMS devices) with one-click **Analyze** buttons.
  - Quick operational prompts for alerts, outages, BGP/OSPF audits, syslogs/eventlogs, and **Oxidized** config checks.
  - Collapsible **MCP Tools Used** trace showing each tool call, arguments, and latency, plus inline graph rendering when MCP returns graphs.
- **Native Pure-PHP MCP Streamable HTTP Client:** Connects directly to `mhajder/librenms-mcp` (`MCP_TRANSPORT=http`), supporting `Mcp-Session-Id`, `text/event-stream` & JSON responses, Bearer authentication, and all read-only MCP tools including:
  - **Alerts & Rules** (`alerts_get`, `alert_get_by_id`, `alert_rules_list`, `logs_alertlog`, ...)
  - **Oxidized Device Configurations** (`oxidized_list`, `oxidized_config_get`, `oxidized_config_search`)
  - **Devices, Ports, BGP/OSPF/VRF, ARP/FDB, Sensors, Syslogs/Eventlogs, Graphs**
- **In-Browser Settings UI (`Overview → Plugins → LibreNMS AI — Settings`):**
  - No `.env` edits required — all settings are stored in LibreNMS's `plugins.settings` table with MCP Bearer Tokens and LLM API Keys **encrypted at rest**.
  - **Bring Your Own LLM (Open WebUI-style):** One-click presets for **OpenAI**, **Ollama (Local)**, **Anthropic Claude**, **Google Gemini**, **OpenRouter**, or any custom OpenAI-compatible endpoint.
  - Built-in **Test MCP Connection**, **Fetch Models**, and **Test LLM Connection** checks.
- **Strictly Read-Only Design:** Intended to pair with `READ_ONLY_MODE=true` on `librenms-mcp` for safe NOC triage and investigation.

---

## Prerequisites

1. **LibreNMS 26.x+** with Composer plugins enabled and **PHP 8.2+** (with `curl` and `pdo_sqlite` extensions).
2. A running **`mhajder/librenms-mcp`** instance with `MCP_TRANSPORT=http` reachable from your LibreNMS server.
3. An LLM endpoint/key of your choice (OpenAI, Anthropic, Google Gemini, OpenRouter, or a local Ollama / vLLM server).
4. **Optional (Recommended for PDF Manuals & Attachments):** Install `poppler-utils` (`pdftotext`) for the fastest, cleanest page-numbered PDF text extraction on large vendor manuals:
   ```bash
   sudo apt install poppler-utils
   ```
   *(If `poppler-utils` is not installed, `librenms-ai` automatically falls back to a built-in pure-PHP PDF text extractor.)*

### Example `librenms-mcp` Docker Compose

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
./lnms plugin:add community/librenms-ai 1.6.2
php artisan config:clear && php artisan view:clear && php artisan route:clear
```

### Enable & Configure in the LibreNMS UI

1. In LibreNMS, go to **Overview → Plugins → Plugin Admin** and enable **ai**.
2. Refresh the page and open **Overview → Plugins → LibreNMS AI — Settings** (or `/plugin/ai/settings`).
3. Under **Connections & LLM → 1. LibreNMS Data Backend & MCP Connector**:
   - Choose **Native Direct + MCP Backup (Recommended)** (default — runs 23 core LibreNMS & Oxidized tools directly in PHP with ~5ms latency, and uses `librenms-mcp` automatically as backup & for extra tools like graphs/billing/writes) or **Native Direct Only** (100% standalone, no MCP server needed).
   - Optionally enter your MCP URL (e.g. `http://192.168.x.x:8220/mcp`) and `MCP_HTTP_BEARER_TOKEN` (stored encrypted at rest), then click **Test MCP Connection**.
4. Under **2. LLM Provider**:
   - Pick a quick preset (**OpenAI**, **Ollama**, **Anthropic Claude**, **Google Gemini**, **OpenRouter**) or enter a custom OpenAI-compatible Base URL.
   - Enter your API key (optional for local Ollama) and choose a model (use **Fetch** to populate models from your provider).
   - Click **Test LLM Connection**.
5. Click **Save Settings**.
6. Click the **AI** button right next to **Alerts** in the top navbar (for the slide-over drawer) or open **Overview → Plugins → LibreNMS AI** for the full workspace.

---

## Indexing Global Vendor Manuals & Release Notes

To make large (hundreds-of-pages) vendor PDF manuals and software release notes (e.g., Alcatel-Lucent AOS6/AOS8, HPE/Aruba, Huawei, Cisco, FortiOS) searchable across all chats via `knowledge_search_manuals`:

```bash
# Optional, but recommended for instant FTS5 search & exact page numbers on 5+ huge PDF manuals:
sudo apt install php-sqlite3 poppler-utils

# Bulk index all PDF/TXT/MD files in a folder (recursively skips already-indexed files):
cd /opt/librenms
php artisan ai:index-manuals /tmp/manuals

# Index a single manual:
php artisan ai:index-manuals "/tmp/manuals/AOS 8.11R01 Release Notes.pdf"

# Specify a vendor/OS tag explicitly (e.g. aos6, aos8, hpe, huawei, cisco, fortios):
php artisan ai:index-manuals /tmp/manuals/aos8 --vendor=aos8

# Force re-indexing of manuals that are already in the library:
php artisan ai:index-manuals /tmp/manuals --force
```

> **Tip:** Installing `sudo apt install php-sqlite3 poppler-utils` is optional (the plugin works out-of-the-box with pure-PHP fallbacks), but makes searching 5+ huge PDF manuals instant with exact page numbers. If you install `php-sqlite3` after indexing, re-run `php artisan ai:index-manuals <folder> --force` once to migrate the index to SQLite FTS5.

You can also upload PDFs, scan a local folder, or run a live **Test Manual Search** directly in the browser under **Overview → Plugins → LibreNMS AI — Settings → Global Vendor Manual & Release Notes Library**.

---

## Proactive NOC Digests, Alert Auto-Triage & Dashboard Widget

- **Scheduled NOC Digest (`php artisan ai:digest`):** Configure a Slack, Microsoft Teams, Telegram, or generic JSON webhook in AI Settings and run via cron (e.g. `30 7 * * * cd /opt/librenms && php artisan ai:digest`). Use `--dry-run` to preview in your terminal.
- **Alert Auto-Triage (`php artisan ai:triage-alert <alert_id>`):** Automatically investigates an alert across LibreNMS MCP, Graylog, Oxidized, Nautobot, and your indexed vendor manuals, then delivers a root-cause card to your webhook.
- **Native Dashboard Widget:** On your LibreNMS Dashboard, click **Add Widgets → LibreNMS AI Assistant** for instant 1-click Morning Briefings, Alert Correlation, Self-Health checks, and Quick Ask.
- **Device AI Tab (`🩺 Diagnose`):** Open any device's **AI** tab and click **Diagnose** (first button on the left) for a zero-prompt full-device health & anomaly investigation, plus **Topology Map** (renders visual Mermaid.js diagrams) and **Upgrade Check**.
- **New NOC Runbooks:** `/upgrade-check`, `/migrate` (cross-vendor AOS6/AOS8 → HPE/Huawei config translator), and `/topology` (LLDP/CDP Mermaid blast-radius diagram).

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

In-browser settings at `/plugin/ai/settings` always take precedence, so `.env` edits are not needed. If you prefer environment defaults, these variables are supported:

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

## Development & Tests

```bash
find src config routes tests -name '*.php' -exec php -l {} +
php -d zend.assertions=1 -d assert.exception=1 tests/unit.php
php -d zend.assertions=1 -d assert.exception=1 tests/blade-compile.php
```
