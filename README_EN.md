# Site Connector — Analytics & MCP

A WordPress plugin that connects a site to Google Analytics 4 (GA4), Google Search Console, first-party site-event reporting, and AI clients through an authenticated Model Context Protocol (MCP) endpoint. WooCommerce reporting is optional: the core plugin works without WooCommerce, while product and order tools are enabled only when WooCommerce is active.

**Documentation:** [فارسی](README.md) · [MCP setup (English)](docs/MCP_SETUP_EN.md) · [MCP setup (فارسی)](docs/MCP_SETUP_FA.md) · [Architecture](docs/ARCHITECTURE.md) · [Changelog](CHANGELOG.md)

> This project is distributed as an independent GitHub plugin. It has not yet been submitted to or approved by the official WordPress Plugin Directory. Review the security and operational notes before enabling it on a production site.

## Features

### Google integrations

- OAuth 2.0 connection to Google Analytics Data API and Google Search Console API.
- Read-only reporting for GA4 and Search Console.
- Per-site configuration: the Search Console property defaults to the current WordPress site URL; the GA4 property ID is intentionally left blank until configured by the site owner.
- OAuth client secrets and access/refresh tokens are encrypted before storage using AES-256-GCM and WordPress salts.

### MCP server for AI tools and agents

- Authenticated JSON-RPC 2.0 endpoint over HTTP POST:
  `https://YOUR-SITE.example/wp-json/site-connector/v1/mcp`
- Dedicated high-entropy Bearer token. Only its SHA-256 hash is stored in WordPress options.
- Optional Origin allowlist for browser-based MCP clients.
- Rate limiting at 120 requests per minute per token/IP key.
- Read-only tools are enabled by default. Draft/private content access and write tools are separate settings and are disabled by default.
- Legacy endpoint `wp-json/epc/v1/mcp` remains registered for existing installations.

The endpoint is intentionally limited: it does not expose arbitrary SQL, shell execution, PHP execution, raw WordPress options, user password hashes, or plugin/theme file editing. It is a JSON-RPC HTTP POST endpoint; standalone GET/SSE streaming is not implemented.

### WordPress content and events

- Search, list, and read supported WordPress content types.
- Optional tools to create drafts and update drafts.
- First-party event tracking for configured inquiry, call, WhatsApp, JoinChat, and form-submit-attempt interactions.
- The form event records an attempt, not proof of a successful form submission.

### Optional WooCommerce tools

When WooCommerce is active, the plugin adds product search/details and aggregated order reporting. MCP order tools omit customer names, email addresses, phone numbers, postal addresses, and IP addresses. An optional product-content tool can update product text fields; it does not update price or stock.

### Exportable reports

- Builds ZIP reports containing CSV and JSON data for connected GA4, Search Console, local site events, and (when available) WooCommerce sales.
- Includes manifest and data-quality information to help downstream analysis understand missing sources and limitations.
- CSV formula-leading values are escaped by the exporter.

## Requirements

- WordPress 6.2 or newer.
- PHP 7.4 or newer.
- HTTPS strongly recommended and required for safe OAuth/Bearer-token use.
- PHP OpenSSL for encrypted Google credentials.
- PHP ZipArchive or the WordPress PclZip fallback for ZIP exports.
- WooCommerce is optional and required only for product/order reports.

## Installation

### Install from a release ZIP

1. Download the latest release ZIP from the repository's **Releases** page.
2. In WordPress, open **Plugins → Add New Plugin → Upload Plugin**.
3. Upload the ZIP and activate **Site Connector – Analytics & MCP**.
4. Open **Settings → Site Connector** to configure Google services and MCP.

### Install from source

Clone this repository into `wp-content/plugins/site-connector-analytics-mcp`:

```bash
git clone https://github.com/mohammad-amin-eskandari/wp-site-connector.git site-connector-analytics-mcp
```

Then activate it in **Plugins** in the WordPress admin area.

Before upgrading an existing installation, create a full database and files backup. Do not run two copies of this plugin at the same time. The 1.3.0 migration keeps the legacy `epc_*` option/table identifiers so existing installations can retain their settings and event data.

## Configure Google Analytics 4 and Search Console

1. Create or select a project in Google Cloud.
2. Enable **Google Analytics Data API** and **Google Search Console API**.
3. Create an OAuth 2.0 client with application type **Web application**.
4. Copy the exact **Authorized redirect URI** displayed on the plugin settings page into the OAuth client configuration. It generally resembles:

   ```text
   https://YOUR-SITE.example/wp-admin/admin-post.php?action=epc_google_callback
   ```

5. Enter the OAuth Client ID and Client Secret in **Settings → Site Connector**.
6. Enter the numeric GA4 Property ID and the exact Search Console property URL.
7. Save, authorize Google, and run the connection test.

The requested Google permissions are read-only. Google OAuth projects left in Testing mode may issue refresh tokens with limited lifetime; review Google's current OAuth publishing requirements before relying on unattended reporting.

## Connect an MCP client

1. Open **Settings → Site Connector** in WordPress.
2. Enable the MCP gateway and save settings.
3. Select **Generate/rotate MCP token**. Copy the token immediately; it is shown only once.
4. Configure the MCP client with the endpoint URL and this HTTP header:

   ```http
   Authorization: Bearer YOUR_MCP_TOKEN
   ```

5. Test `initialize`, `tools/list`, and then a read-only tool such as `site_overview`.

Never place the token in a URL, query parameter, public prompt, screenshot, issue, or source file. Rotate it immediately if it may have been exposed. For browser-based clients, add the exact client Origin to the allowlist. Server-to-server clients generally do not send an Origin header.

See [the full MCP setup guide](docs/MCP_SETUP_EN.md) for sample JSON-RPC requests and troubleshooting.

## Available MCP tools

| Tool | Purpose | Availability |
|---|---|---|
| `site_overview` | Basic site metadata and integration status | Core |
| `site_public_settings` | Small allowlist of non-secret site settings | Core |
| `site_navigation_menus` | Public navigation menus | Core |
| `site_taxonomy_terms` | Public taxonomy terms | Core |
| `content_search` | Search published content | Core |
| `content_list` | List content with pagination | Core |
| `content_get` | Read content by ID | Core |
| `analytics_ga4_report` | Bounded GA4 reports | Google configured |
| `search_console_report` | Search Console performance data | Google configured |
| `site_events_report` | Aggregate locally tracked events | Core |
| `woocommerce_products_search` | Search WooCommerce products | WooCommerce active |
| `woocommerce_product_get` | Get WooCommerce product details | WooCommerce active |
| `woocommerce_orders_summary` | Aggregate order summary without customer PII | WooCommerce active |
| `woocommerce_orders_list` | Limited order list without customer PII | WooCommerce active |
| `content_create_draft` | Create a post/page draft | Write tools enabled |
| `content_update_draft` | Update an existing draft | Write tools enabled |
| `woocommerce_update_product_content` | Update selected product text fields | Write tools + WooCommerce |

The endpoint limits GA4, Search Console, and event-report output to at most 250 rows and restricts report ranges to 365 days. Order summaries are also bounded; check the tool response for truncation indicators.

## Security and privacy

- MCP is disabled until explicitly enabled by a site administrator.
- A dedicated token is required for JSON-RPC POST requests; only the token hash is stored.
- OAuth secrets and tokens are encrypted with AES-256-GCM using WordPress salts.
- Browser Origins can be restricted with an exact allowlist.
- Requests are rate-limited.
- MCP tools do not expose customer contact/address/IP fields, user password hashes, raw WordPress options, or arbitrary code/database execution.
- Private content reading and write-capable tools are separate opt-in settings and disabled by default.
- Local event tracking stores event type/time, page path, product ID, session identifier, UTM values, and referrer host. The plugin does not store raw form contents or the visitor's IP in its event table. Site owners should disclose analytics/event collection in their privacy notice and configure consent controls as required by applicable law.

This project has not undergone an independent security audit. Do not treat the safeguards described here as a substitute for a review of your own hosting, plugins, MCP client, and data-protection obligations. Report suspected vulnerabilities privately; see [SECURITY.md](SECURITY.md).

## Compatibility notes

- WooCommerce is optional.
- The new MCP endpoint is `site-connector/v1/mcp`.
- The legacy MCP endpoint `epc/v1/mcp` is kept for backward compatibility.
- Legacy `EPC_*` PHP identifiers and `epc_*` database keys are intentionally retained in this release to avoid breaking existing installations; they are internal compatibility names, not the public product brand.
- The old `epc` tracking REST namespace is also retained for existing tracking integrations.

## Development and quality checks

The repository includes a GitHub Actions workflow that runs PHP syntax checks. It is not a full WordPress integration test suite. For deployment, test on a staging WordPress site with the exact PHP version, caching/security plugins, web server, and MCP client used in production.

```bash
find . -type f -name '*.php' -print0 | xargs -0 -n1 php -l
```

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
