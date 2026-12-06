<?php

declare(strict_types=1);

return [
    // LibreNMS-MCP Streamable HTTP server settings
    'mcp_url' => env('AI_PLUGIN_MCP_URL', ''),
    'mcp_bearer_token' => env('AI_PLUGIN_MCP_BEARER_TOKEN', ''),
    'mcp_verify_ssl' => filter_var(env('AI_PLUGIN_MCP_VERIFY_SSL', true), FILTER_VALIDATE_BOOL),
    'mcp_timeout' => (int) env('AI_PLUGIN_MCP_TIMEOUT', 30),

    // LLM Provider settings: openai_compatible | anthropic | gemini
    'llm_provider' => env('AI_PLUGIN_LLM_PROVIDER', 'openai_compatible'),
    'llm_base_url' => env('AI_PLUGIN_LLM_BASE_URL', 'https://api.openai.com/v1'),
    'llm_api_key' => env('AI_PLUGIN_LLM_API_KEY', ''),
    'llm_model' => env('AI_PLUGIN_LLM_MODEL', 'gpt-4o-mini'),
    'llm_temperature' => (float) env('AI_PLUGIN_LLM_TEMPERATURE', 0.2),
    'llm_max_tokens' => (int) env('AI_PLUGIN_LLM_MAX_TOKENS', 4096),
    'llm_verify_ssl' => filter_var(env('AI_PLUGIN_LLM_VERIFY_SSL', true), FILTER_VALIDATE_BOOL),
    'llm_timeout' => (int) env('AI_PLUGIN_LLM_TIMEOUT', 90),

    // Agent & Feature toggles
    'max_tool_steps' => (int) env('AI_PLUGIN_MAX_TOOL_STEPS', 8),
    'max_tool_chars' => (int) env('AI_PLUGIN_MAX_TOOL_CHARS', 14000),
    'tool_filter_mode' => env('AI_PLUGIN_TOOL_FILTER_MODE', 'smart'), // smart | all
    'enable_plugin_bridges' => filter_var(env('AI_PLUGIN_ENABLE_BRIDGES', true), FILTER_VALIDATE_BOOL),
    'enable_self_diagnostics' => filter_var(env('AI_PLUGIN_ENABLE_SELF_DIAG', true), FILTER_VALIDATE_BOOL),
    'enabled_bridges' => ['graylog' => true, 'nautobot' => true, 'akvorado-flow' => true, 'semaphore' => true],
    'enable_streaming' => filter_var(env('AI_PLUGIN_ENABLE_STREAMING', true), FILTER_VALIDATE_BOOL),
    'enable_clickable_links' => filter_var(env('AI_PLUGIN_ENABLE_LINKS', true), FILTER_VALIDATE_BOOL),
    'enable_export' => filter_var(env('AI_PLUGIN_ENABLE_EXPORT', true), FILTER_VALIDATE_BOOL),
    'enable_slash_runbooks' => filter_var(env('AI_PLUGIN_ENABLE_RUNBOOKS', true), FILTER_VALIDATE_BOOL),
    'enable_history' => filter_var(env('AI_PLUGIN_ENABLE_HISTORY', true), FILTER_VALIDATE_BOOL),
    'history_max_conversations' => (int) env('AI_PLUGIN_HISTORY_MAX', 30),
    'history_retention_days' => (int) env('AI_PLUGIN_HISTORY_RETENTION_DAYS', 0),
    'allowed_access' => env('AI_PLUGIN_ALLOWED_ACCESS', 'all'), // all | global_read | admin
    'access_mode' => env('AI_PLUGIN_ACCESS_MODE', 'read_only'), // read_only | read_write
    'require_write_confirmation' => filter_var(env('AI_PLUGIN_REQUIRE_WRITE_CONFIRM', true), FILTER_VALIDATE_BOOL),
    'block_destructive_deletes' => filter_var(env('AI_PLUGIN_BLOCK_DESTRUCTIVE', true), FILTER_VALIDATE_BOOL),
    'report_header_title' => env('AI_PLUGIN_REPORT_TITLE', 'LibreNMS AI — Investigation Report'),
    'report_include_tools' => filter_var(env('AI_PLUGIN_REPORT_INCLUDE_TOOLS', true), FILTER_VALIDATE_BOOL),
    'device_tab' => filter_var(env('AI_PLUGIN_DEVICE_TAB', true), FILTER_VALIDATE_BOOL),
    'navbar_button' => filter_var(env('AI_PLUGIN_NAVBAR_BUTTON', true), FILTER_VALIDATE_BOOL),
    'system_prompt' => env('AI_PLUGIN_SYSTEM_PROMPT', ''),
    'knowledge_rules' => '',
    'model_profiles' => [],
    'extra_mcp_servers' => [],
    'custom_runbooks' => [],
];
