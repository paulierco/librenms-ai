# Changelog

## 2.30.0 (2026-12-12)

- Local AI Capacity Planning end-to-end pipeline telemetry and bottleneck recommendations.

## 2.29.0 (2026-12-12)

- Team background investigation workload visibility and before/after remediation comparison.

## 2.28.0 (2026-12-12)

- Operational Intelligence Suite: model quality dashboard, alert profiles, contradiction detection, similar incidents & applicability scoring, and structured engineer feedback.

## 2.27.0 (2026-12-12)

- Structured Root Cause Investigation Engine and 100-scenario anonymized LAN incident benchmark library.

## 2.26.1 (2026-12-12)

- Enforce 7-field observed-fact vs hypothesis contract and anti-manufactured-certainty guardrails (`v2.26.0`–`v2.26.1`), following the `2.x` Enterprise LAN Operations Suite (`v2.22`–`v2.25`: async PHP-FPM `curl_multi`, forwarding-aware LAN tracer, 5-class AI memory governance, Markdown/Mermaid/UI polish).

## 1.2.3

- Add **💡 Knowledge** manager modal directly in `/plugin/ai` (`GET /plugin/ai/knowledge`) so every user can view, add, and remove their personal remembered rules & saved query patterns (and admins can also manage global rules/patterns).
- Add inline **Add Global Rule** input in `/plugin/ai/settings` → Section 8.

## 1.2.2

- Add automatic pure-PHP JSON full-text search fallback in `ManualLibraryStore` when `php-sqlite3` (`pdo_sqlite`) is not installed, fixing `could not find driver` during `php artisan ai:index-manuals`.

## 1.2.1

- Fix `Route [device.ai] not defined` on newer LibreNMS 26.x (`components/device/page-tabs.blade.php`) by registering the named route `device.ai` (`GET /device/{device}/ai`) and wrapping `device/tabs/ai.blade.php` in `<x-device.page :device="$device">`.

## 1.2.0

- **Global Vendor Manual & Release Notes Library (`ManualLibraryStore`, SQLite FTS5 + BM25):**
  - Index hundreds-of-pages vendor PDF manuals & software release changelogs once (Alcatel-Lucent `aos6` / `aos8`, `hpe`, `huawei`, `cisco`, `fortios`, etc.) with automatic vendor/OS & document-type detection and page-number tracking.
  - Exposes the **`knowledge_search_manuals`** agentic RAG tool automatically whenever manuals are indexed — the AI searches manuals on demand and cites exact **filename + page number** without bloating unrelated chats.
  - Added **`php artisan ai:index-manuals {path} {--vendor=} {--force}`** CLI command for fast bulk indexing of folders like `/tmp/manuals/`.
  - Added **Global Vendor Manual & Release Notes Library** management panel in `/plugin/ai/settings` (bulk folder scan, single file upload, indexed manuals table, and delete).

## 1.1.0

- **File & PDF Manual Attachments (`AttachmentStore`):**
  - Upload vendor **PDF manuals (`.pdf`)**, configs/logs (`.txt`, `.log`, `.cfg`, `.conf`, `.md`, `.csv`, `.json`, `.yaml`, `.xml`), and images (`.png`, `.jpg`, `.webp`) up to 15 MB via the `📎` paperclip button or the **My Manuals & Files** sidebar library on `/plugin/ai`.
  - Extracts PDF text via `pdftotext` (with a built-in pure-PHP FlateDecode PDF fallback), splits large manuals into searchable chunks, and automatically injects the most relevant excerpts for each question.
  - Strictly private per LibreNMS `user_id` (`storage/app/librenms-ai/attachments/user_{id}/`) with click-to-attach/detach chips and 1-click delete.

## 1.0.0

- **Configurable Read-Only / Read-Write Access Mode (`WriteActionManager`):**
  - **Read-Only (default):** Server-side policy filter blocks all mutating MCP tools even if `librenms-mcp` has `READ_ONLY_MODE=false`.
  - **Read-Write (admin-only opt-in):** Enables write MCP tools (`alert_ack`, `device_maintenance`, `device_update`, `oxidized_reload`, etc.) exclusively for LibreNMS administrators.
- **Human-in-the-Loop Approval Cards:** When enabled (default), proposed write actions pause and display an amber **Approve & Execute / Cancel** card in both `/plugin/ai` and the slide-over drawer showing the exact tool and JSON arguments (15-minute TTL, single-use, strictly scoped to the requesting admin).
- **Destructive-Delete Guard:** Enabled by default to block `*_delete`, `*_remove`, `*_destroy`, `*_purge`, and `*_reboot` tools even in Read-Write mode.
- **LibreNMS Eventlog Audit Logging:** Every approved/executed write action is automatically recorded in LibreNMS's `eventlog` (`type = ai-plugin`) with username, tool, arguments, and status.

## 0.9.0

- **LibreNMS Self-Diagnostics & Performance Troubleshooting (`SelfDiagnosticsService`, Admin-Only & Read-Only):**
  - `self_poller_health`: Inspects `pollers`, `poller_cluster`, overdue/unpolled devices, and the top slowest-polling devices hurting LibreNMS performance.
  - `self_mysql_diagnostics`: Inspects active/locked queries (`SHOW FULL PROCESSLIST`), InnoDB buffer pool hit ratio, row lock waits, connection pressure, slow queries, and the top 15 largest/bloated database tables.
  - `self_update_and_system`: Diagnoses why LibreNMS isn't updating (git dirty files blocking `daily.sh`, `daily.log` tail), recent `librenms.log` errors, disk space (LibreNMS & RRD), load average, and Laravel `jobs` / `failed_jobs` backlog.
  - `self_device_poll_profile`: Profiles why a specific device takes too long to poll (poll/discovery duration, port/sensor counts, SNMP settings, poller group).
- **Built-in `/health` Slash Runbook:** 1-click full LibreNMS Self-Health & Performance Audit.
- Admin toggle in `/plugin/ai/settings` to enable/disable LibreNMS Self-Diagnostics.

## 0.8.0

- **Knowledge & Learning Engine (`KnowledgeStore`):**
  - **Learned Rules (Global & Private Per-User):** Click **💡 Remember** under any AI answer to save an operational rule or data filter (privately for your account, or globally for all users if admin). Automatically injected into future queries.
  - **Few-Shot Query Pattern Learning (`👍 Save Pattern`):** Save winning `(question → MCP/plugin tool sequence)` pairs with one click so the AI reproduces the exact right tool flow on similar future questions.
  - **Auto-Suggested Learned Hints:** Deterministically detects operational patterns from tool traces (such as a device logging to Graylog instead of LibreNMS syslog) and displays an inline **Save (Personal) / Save (Global) / Dismiss** banner for human approval.
  - **Knowledge Base Manager in `/plugin/ai/settings`:** Review and delete global learned rules and saved few-shot query patterns.

## 0.7.0

- **Token Usage Statistics (`TokenUsageStore`):** Tracks global, per-user, and per-model token usage (requests, prompt tokens, completion tokens, total tokens, tool calls, last used) in `storage/app/librenms-ai/usage.json` with zero DB migrations.
- **Admin Usage Dashboard (`/plugin/ai/settings`):** Added global summary cards, **Usage by User** table (sorted by total tokens), **Usage by Model** table, and a **Reset Stats** button.
- **Live Personal Token Badge (`/plugin/ai`):** Displays each user's own total tokens used in the workspace header and updates live after every reply.

## 0.6.0

- **Per-User Private AI Preferences (`UserPreferencesStore` + `My Prefs` modal):** Every user can customize their own default model, response style (`Concise` / `Balanced` / `Detailed`), "Tools Used" display (`Collapsed` / `Expanded` / `Hidden`), and private **Personal Filtering Notes & Hints** (never shared between users).
- **Granular Admin Controls (`/plugin/ai/settings`):**
  - LLM tuning: **Temperature** (`0.0–1.0`) and **Max Output Tokens** (`512–16384`).
  - Individual per-plugin bridge checkboxes (**Graylog**, **Nautobot**, **Akvorado Flow**, **Semaphore**).
  - Feature toggles: Live SSE streaming, clickable LibreNMS device links, Copy/PDF/Markdown export, slash runbooks, private chat history + max saved chats + auto-prune retention days (preserving pinned chats).
  - **RBAC Access Control:** Restrict AI access to All logged-in users, Admins & Global-Read, or Admins only.
  - **Custom Report Branding:** Configurable PDF/Markdown report header title and toggle for including tool evidence.
  - **Organization Network Knowledge & Data Filtering Rules:** Admin-managed filtering rules automatically injected into every AI query.

## 0.5.0

- **Clickable LibreNMS Deep Links:** Auto-links `device_id=X` and authorized hostnames inside AI answers straight to `/device/device=X`.
- **Alert Storm Correlation:** Added 1-click **Correlate** button in Active Alerts header (and `/correlate` runbook) to group active alerts by common upstream root cause.
- **Native Device `AI` Tab (`AiTab`):** Dedicated **AI** tab on every Device page with 1-click **Full Cross-Plugin Triage**, **Oxidized Security Audit**, **Graylog & Log Errors**, **Ports/Routing/Sensors**, and **Nautobot & Flows** diagnostics.
- **Slash-Command NOC Runbooks:** Type `/` in `/plugin/ai` or the slide-over drawer for built-in (`/morning`, `/handover`, `/correlate`, `/audit`, `/trace`, `/rule`) and custom admin-defined runbooks.
- **In-Chat Model Switcher & Multi-Profile LLMs:** Configure additional LLM model profiles in Settings (with encrypted API keys) and switch models directly from the chat bar.
- **Searchable & Pinnable Chat History:** Search across your private chat titles and messages (`?q=`) and pin important investigations (`POST /plugin/ai/conversations/{id}/pin`).
- **Additional External MCP Servers:** Register extra Streamable HTTP MCP servers in Settings (with encrypted Bearer tokens) alongside `librenms-mcp` and auto-discovered LibreNMS plugins.

## 0.4.0

- **Copy Answer & PDF Export on Every Reply:** Added 1-click **Copy Answer** and **PDF** buttons on every AI response in both the slide-over drawer and `/plugin/ai`.
- **Full Chat Export (PDF & Markdown):** Added an **Export ▾** menu on `/plugin/ai` to export the entire conversation as a print-ready **PDF report** (with rendered tables, code blocks, inline graphs, and tools checked) or **Markdown (`.md`)**.
- **1-Click Findings Report:** Added a **Findings Report** button on `/plugin/ai` that synthesizes the current investigation (or overall network health) into a structured NOC report (Executive Summary, Affected Devices table, Root Cause & Key Findings, Evidence Collected, and Recommended Next Steps) ready to copy or save as PDF.

## 0.3.0

- **Live SSE Step-by-Step Progress (`/plugin/ai/chat/stream`):** Streams real-time investigation status (*"Searching Graylog logs…"*, *"Reading Oxidized device configuration…"*, *"Querying Nautobot Source of Truth…"*, etc.) directly into both the slide-over drawer and full-page workspace, with automatic fallback to `/plugin/ai/chat`.
- **Markdown Tables, 1-Click Copy & Export `.md`:** Renders proper styled HTML tables from Markdown, adds a **Copy** button to every fenced code block, and adds an **Export .md** button on `/plugin/ai` for incident tickets / shift handovers.
- **UI Layout Fix:** Fixed overlapping message bubbles in `/plugin/ai` caused by Bootstrap `.panel-body` clearfix flex interaction and missing `flex-shrink: 0` on message bubbles.

## 0.2.0

- Add automatic **LibreNMS Plugin Discovery & Read-Only Bridges** (`PluginBridgeManager`): auto-detects installed & enabled LibreNMS plugins at runtime and exposes read-only AI tools reusing each plugin's existing configuration and credentials (zero hard dependencies).
- Built-in read-only bridges for:
  - **Graylog (`librenms-graylog`):** device log search & fleet overview/silent-logger/events audit.
  - **Nautobot (`librenms-nautobot`):** Source-of-Truth device details (site, rack, cables, circuits, drift) & fleet overview.
  - **Akvorado Flow (`librenms-akvorado`):** global top talkers & per-device NetFlow/sFlow traffic breakdown.
  - **Semaphore (`librenms-semaphore`):** read-only Ansible projects, templates & recent task statuses.
- Display discovered plugin bridges and enable/disable toggle in `/plugin/ai/settings`.

## 0.1.5

- Add private per-user **Chat History** (`ChatHistoryStore`) persisted server-side per LibreNMS `user_id` (`storage/app/librenms-ai/users/user_{id}.json`), strictly isolated so conversations are never shared between users.
- Add **My Chat History** panel in `/plugin/ai` sidebar and a **History** switcher in the slide-over drawer to browse, resume, or delete past conversations.
- Update **New Chat** to start a fresh thread without deleting previous conversations.

## 0.1.4

- Replace the text-only MCP loading message with a cleaner animated 3-dot `Thinking…` indicator in both the slide-over drawer and full-page workspace.

## 0.1.3

- Add draggable left-edge resize handle on the slide-over AI drawer (persists preferred width in `localStorage`).
- Persist chat history (including MCP tool traces and images) across page refreshes and share it between the slide-over drawer and the full-page `/plugin/ai` workspace.
- Add **Drawer ↙** button on `/plugin/ai` to switch back to the previous LibreNMS page and automatically re-open the slide-over drawer with the same conversation, plus a **New Chat** button in the drawer header.

## 0.1.2

- Fix admin detection in LibreNMS 26.x (`SettingsStore::isAdminUser()`) using `can('plugin.admin')`, `hasRole('admin')`, and `level >= 10` so `Overview → Plugins → LibreNMS AI — Settings` and the Settings buttons are visible to LibreNMS administrators.

## 0.1.1

- Fix `No hint path defined for [ai]` when rendering `MenuEntryHook` views in `layouts/menu.blade.php` by registering the `ai` Blade view namespace alongside `ai_plugin` in `AiServiceProvider`.

## 0.1.0

- Initial release of `community/librenms-ai`.
- Pure-PHP MCP Streamable HTTP client (`McpClient`) supporting `mhajder/librenms-mcp` (`MCP_TRANSPORT=http`), Bearer auth, `Mcp-Session-Id`, SSE/JSON responses, alert tools, and Oxidized configuration tools.
- Multi-provider LLM client (`LlmClient`) supporting OpenAI-compatible (OpenAI, Ollama, vLLM, OpenRouter), Anthropic Claude, and Google Gemini native APIs with tool calling and model discovery.
- Smart tool selection and multi-step read-only agent loop (`AiAgentService`) with transparent tool execution traces and inline graph image support.
- Top-bar `AI` icon next to `Alerts` with context-aware slide-over chat drawer.
- Full-page workspace (`Overview → Plugins → LibreNMS AI`) with live authorized Active Alerts sidebar and one-click Analyze actions.
- In-browser admin settings (`Overview → Plugins → LibreNMS AI — Settings`) with encrypted secret storage in LibreNMS `plugins.settings` and live MCP/LLM connection testers.
