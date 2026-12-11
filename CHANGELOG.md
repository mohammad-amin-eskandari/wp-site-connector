# Changelog

## 1.3.2

- Renamed the plugin to Site Connector – Analytics & MCP (slug site-connector-analytics-mcp) for the WordPress.org directory.
- Escaped remaining admin output and prepared the events report SQL inline.
- Switched export file handling to the WP_Filesystem API and wp_delete_file-safe cleanup.

## 1.3.0

- Generalized the plugin name and admin-facing branding for use across WordPress sites.
- Made WooCommerce optional; commerce tools are available only when WooCommerce is active.
- Defaulted the Search Console property to the current site's URL and removed the hard-coded GA4 property ID.
- Added the public MCP endpoint namespace `site-connector/v1/mcp` while retaining the legacy route.
- Retained legacy option/table identifiers to avoid breaking existing installations.

## 1.2.0

- Removed the previous marketplace integrations from the UI and reporting workflow.
- Kept read-only Google Analytics 4 and Search Console connections.
- Added the MCP JSON-RPC endpoint over WordPress REST API.
- Added Bearer token generation, hash-only storage, token rotation, rate limiting, and Origin checks.
- Added MCP tools for site metadata, content, WooCommerce products/orders (without customer PII), GA4, Search Console, and tracked site events.
- Added optional write tools, disabled by default.

## 1.1.0

- Initial standalone WordPress plugin for Google OAuth, WooCommerce reporting, first-party event tracking, and ZIP/CSV/JSON exports.
