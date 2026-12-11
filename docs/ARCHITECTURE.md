# Architecture Overview

The plugin is organized as a small WordPress plugin with service classes loaded by `site-connector-analytics-mcp.php`.

## Main components

| Component | Responsibility |
|---|---|
| `EPC_Security` | Read plugin settings, encrypt/decrypt OAuth secrets, and record operational logs. |
| `EPC_Google` | Manage the Google OAuth flow and call the GA4 and Search Console APIs. |
| `EPC_Tracker` | Enqueue first-party tracking scripts, register tracking routes, and attach attribution data to WooCommerce orders when available. |
| `EPC_Exporter` | Collect bounded reporting data and build ZIP/CSV/JSON exports. |
| `EPC_Admin` | Provide the settings screen, Google connection actions, MCP token rotation, and report export controls. |
| `EPC_MCP` | Register the authenticated MCP JSON-RPC endpoint, define available tools, and dispatch tool calls. |

## Request flow

1. WordPress loads the main plugin file on `plugins_loaded`.
2. Service classes are initialized and register their WordPress hooks.
3. An administrator configures Google OAuth and/or enables MCP in the settings screen.
4. MCP clients send JSON-RPC requests to the REST endpoint with a Bearer token.
5. The endpoint verifies the token, checks an Origin when present, applies rate limiting, and dispatches an allowlisted tool.
6. Optional WooCommerce-specific tools are added only when WooCommerce is active.

## Persistence

The plugin stores configuration in the legacy WordPress option key `epc11_settings` and writes local event and operational log records to prefixed database tables. The `epc_*` names are intentionally retained in 1.3.0 for upgrade compatibility; changing them requires a planned database migration.

## Security boundaries

- Google OAuth requests use read-only scopes.
- OAuth secrets and tokens are encrypted using AES-256-GCM and key material derived from WordPress salts.
- MCP uses a dedicated administrator-generated Bearer token; only its SHA-256 hash is stored.
- MCP tool definitions are allowlisted and bounded. The endpoint does not provide arbitrary SQL, shell, PHP, plugin/theme editing, or raw option access.
- Private content reads and write-capable tools are separately gated by settings.
- Event records include a session identifier and attribution fields; site owners remain responsible for their privacy disclosures and consent requirements.

## Current testing boundary

The repository's CI performs PHP syntax checks. It does not currently run a full WordPress bootstrap, database migration suite, OAuth integration test, or end-to-end MCP client test. Use a staging WordPress installation before production deployment.
