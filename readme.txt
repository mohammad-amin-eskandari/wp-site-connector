=== Eskandari Analytics Connector for MCP ===
Contributors: mohammadamineskandari
Tags: analytics, google-analytics, search-console, mcp, woocommerce
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.5.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect Google Analytics 4, Search Console, WordPress, and optional WooCommerce data to MCP clients.

== Description ==

Eskandari Analytics Connector for MCP helps site administrators connect Google Analytics 4 and Google Search Console, export site reports, optionally record consent-based visitor events, and expose selected WordPress data through an authenticated MCP endpoint.

* Connect Google Analytics 4 and Google Search Console using administrator-configured OAuth 2.0 credentials and read-only scopes.
* Export analytics, search performance, and optional WooCommerce reports as ZIP, CSV, and JSON.
* Rebuild the Search Console Pages (indexing) report per coverage state (404, Crawled - currently not indexed, Discovered - currently not indexed, duplicates, noindex, redirects, ...) by inspecting URLs through the URL Inspection API, with sample URLs per state.
* Report rich results (Product snippets, Merchant listings, Breadcrumbs, FAQ), submitted sitemaps, HTTPS health and Core Web Vitals (Chrome UX Report; optional Google API key).
* Optionally record on-site interactions such as call clicks, inquiry clicks, WhatsApp clicks, and form submission attempts.
* Attribute visits with UTM source, medium, campaign, landing path, referring domain, and a random session identifier.
* Provide an authenticated MCP Streamable HTTP / JSON-RPC endpoint for compatible AI agents.
* Keep MCP disabled by default. Private content access and content-writing tools are separately controlled by administrator settings.
* WooCommerce is optional. Core site, Google, and MCP features can operate without it.

Visitor event tracking and attribution are disabled by default. When enabled, the relevant script runs only after the visitor allows the statistics category through a compatible WP Consent API consent manager. The WP Consent API integration does not display a consent banner; install and configure a compatible consent-management plugin.

== Installation ==

1. Upload the `eskandari-analytics-connector-for-mcp` folder to the `/wp-content/plugins/` directory, or install the ZIP through the WordPress Plugins screen.
2. Activate Eskandari Analytics Connector for MCP from the Plugins screen.
3. Open Settings -> Eskandari Analytics Connector for MCP.
4. To connect Google services, enter your Google OAuth Client ID and Client Secret, save the settings, and complete the Google authorization flow.
5. To use MCP, enable the endpoint, generate a Bearer token, and configure a compatible MCP client with the endpoint and token.
6. To use visitor event tracking, install and configure a consent-management plugin that supports WP Consent API. Then explicitly enable the desired tracking options in the plugin settings.

WooCommerce is required only for product and order reporting and order attribution.

== Changelog ==

= 1.5.1 =
* Use get_sitemap_url() instead of a hardcoded sitemap path.

= 1.5.0 =
* New: URL Inspection scan (sitemaps + Search Console pages + published content), stored locally and resumable within Google's daily quota (about 2,000 inspections per property).
* New: index status summary per coverage state, canonical mismatches, sitemap cross-check, crawl freshness, rich results and HTTPS indicators.
* New: Core Web Vitals from the Chrome UX Report (origin and top pages), sitemap status and property check.
* New: ZIP report now includes index status, rich results, Core Web Vitals, HTTPS, sitemaps, search appearance and search-type files; 480-day range option.
* New MCP tools: search_console_index_summary, _index_urls, _index_scan, _inspect_url, _rich_results_summary, _sitemaps, _properties, _https_report, _core_web_vitals. search_console_report gains search_type, data_state and page/query filters.
* Fix: Domain properties (sc-domain:example.com) could not be saved.
* Fix: searchAppearance combined with another dimension is now rejected with a clear message instead of a Google API error.
* Fix: report files are appended instead of re-read and rewritten for every chunk (large exports no longer exhaust memory).

== Frequently Asked Questions ==

= Is visitor tracking enabled after installation? =

No. Event tracking and attribution are disabled by default. An administrator must enable them, and the visitor must allow the statistics category through WP Consent API.

= Does the plugin display a cookie banner? =

No. It reads consent from WP Consent API. Install and configure a compatible consent-management plugin to collect and manage visitor choices.

= Does the plugin send visitor analytics to its developer? =

No. Event and attribution records are stored in the site's own WordPress database. The plugin author does not receive these records.

= Is WooCommerce required? =

No. WooCommerce is optional and is used only for WooCommerce-specific product, order, and attribution features.

= Is the MCP endpoint enabled by default? =

No. An administrator must enable it and create a Bearer token. Keep the token private and share it only with trusted MCP clients.

= Can an MCP client edit content? =

Writing tools are optional and disabled by default. An administrator must explicitly enable them. Private content access is a separate setting.

== Privacy ==

The following applies when the relevant optional features are enabled:

* Visitor event tracking: With administrator opt-in and valid statistics consent through WP Consent API, the plugin can record event type, timestamp, page path, product ID, a random session identifier, referring domain, and UTM source, medium, and campaign values.
* Cookies: The optional tracking features may set first-party cookies named `eacm_sid` and `eacm_attribution`. They can remain in the visitor's browser for up to 30 days. When statistics consent is withdrawn, the scripts stop recording events and remove these cookies.
* Storage: Event records are stored in a custom table in the site's WordPress database. If WooCommerce attribution is enabled, attribution values may also be stored as order metadata. The site owner controls the database and its retention.
* Google services: When an administrator configures and authorizes Google Analytics 4 or Search Console, the plugin sends OAuth authorization/token requests and report queries to Google APIs. See Google's Privacy Policy: https://policies.google.com/privacy.
* MCP: The endpoint is disabled by default. When enabled, an external MCP client holding the Bearer token can request the data permitted by the administrator's settings. Data returned to that client is subject to the client's own privacy terms.

The plugin does not send visitor event data to the plugin author. Site administrators should add details about their use of this plugin to their own privacy policy and choose an appropriate data-retention policy.

== External Services ==

This plugin can communicate with Google only after an administrator configures Google OAuth credentials and authorizes the connection.

* Chrome UX Report API: only if an administrator saves a Google API key, the plugin sends the site origin and page URLs to Google to read public Core Web Vitals data.
* Google OAuth 2.0: Used to authorize read-only access to the administrator-selected Google Analytics 4 and Search Console properties. The plugin sends the OAuth Client ID, authorization code, redirect URI, and token-exchange parameters to Google's OAuth endpoints.
* Google Analytics Data API: Used to retrieve the GA4 reports requested by the administrator. The plugin sends report dimensions, metrics, date ranges, and the selected GA4 property identifier.
* Google Search Console API: Used to retrieve search-performance reports requested by the administrator. The plugin sends the selected Search Console property, date range, and report dimensions.
* Google service information: https://policies.google.com/privacy.

The optional MCP endpoint runs on the site's own WordPress REST API. When the administrator connects an external AI client, the client sends authenticated requests to the site and receives the data allowed by the plugin settings. The WP Consent API integration is local and is used only to read the visitor's consent state.

== Changelog ==

= 1.4.0 =
* Renamed the plugin and its text domain to Eskandari Analytics Connector for MCP (eskandari-analytics-connector-for-mcp).
* Added EACM-prefixed PHP symbols, options, transients, hooks, tables, admin slugs, asset handles, and tracking cookies.
* Added a non-destructive migration for existing settings and event/log tables; legacy data and credentials remain in place.
* Removed the duplicate REST namespace constant definition and guarded plugin constants against redefinition.
* Replaced the PclZip fallback with ZipArchive and a clear administrator-facing error when the extension is unavailable.
* Moved report work files into a random, protected uploads directory and used the WordPress Filesystem API for file writes and cleanup.
* Restricted event tracking routes to enabled tracking, valid consent, a dedicated nonce, a matching 32-character session cookie, validated arguments, and rate limiting.
* Separated attribution-only processing so event tracking assets are not loaded when event tracking is disabled.
* Retained earlier MCP endpoint aliases and legacy order-attribution reads for upgrade compatibility.

= 1.3.2 =
* Fixed PHP symbol collisions with the legacy Electropas Connector by using plugin-specific class, constant, and localized JavaScript names.
* Renamed the public plugin title to Site Connector – Analytics & MCP.
* Disabled visitor event tracking and attribution by default.
* Require a configured WP Consent API consent type and allowed statistics consent before tracking.
* Stop tracking and remove first-party tracking cookies when statistics consent is withdrawn.
* Added tracking controls and privacy information to the settings page.
* Expanded readme documentation for privacy and external services.

== Upgrade Notice ==

= 1.4.0 =
This release introduces a new plugin slug and namespaced storage. Existing settings, Google credentials, MCP tokens, database records, and legacy MCP routes are retained during migration.
