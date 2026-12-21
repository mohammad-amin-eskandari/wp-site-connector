<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Read-mostly Model Context Protocol endpoint for Eskandari Analytics Connector for MCP.
 * Uses the MCP Streamable HTTP JSON-RPC POST transport (legacy-compatible
 * protocol negotiation, no session state). All access requires a dedicated
 * bearer token created by a site administrator.
 */
class EACM_Server {
    private $google;
    private $index;

    public function __construct($google, $index = null) {
        $this->google = $google;
        $this->index = $index;
        add_action('rest_api_init', array($this, 'register_routes'));
        add_filter('rest_pre_serve_request', array($this, 'cors_headers'), 10, 4);
    }

    public function register_routes() {
        $route = array(
            'methods' => WP_REST_Server::ALLMETHODS,
            'callback' => array($this, 'handle_request'),
            'permission_callback' => array($this, 'authorize_request'),
        );
        // Keep both namespaces used by earlier releases available for existing MCP clients.
        foreach (array_unique(array(EACM_REST_NS, EACM_LEGACY_REST_NS, EACM_PREVIOUS_REST_NS)) as $namespace) {
            register_rest_route($namespace, '/mcp', $route);
        }
    }

    private function config() {
        $s = EACM_Security::settings();
        return array(
            'enabled' => !empty($s['mcp_enabled']),
            'write_enabled' => !empty($s['mcp_write_enabled']),
            'private_read' => !empty($s['mcp_private_read']),
            'token_hash' => isset($s['mcp_token_hash']) ? (string) $s['mcp_token_hash'] : '',
            'allowed_origins' => isset($s['mcp_allowed_origins']) ? (string) $s['mcp_allowed_origins'] : '',
        );
    }

    private function origin_is_allowed($origin) {
        $origin = trim((string) $origin);
        if ($origin === '') { return true; }
        $cfg = $this->config();
        $allowed = preg_split('/\r\n|\r|\n/', $cfg['allowed_origins']);
        $origin = untrailingslashit($origin);
        foreach ($allowed as $item) {
            $item = untrailingslashit(trim($item));
            if ($item === '' || $item === '*') { continue; }
            $parts = wp_parse_url($item);
            if (!$parts || empty($parts['scheme']) || empty($parts['host']) || !in_array(strtolower($parts['scheme']), array('http', 'https'), true)) { continue; }
            $candidate = strtolower($parts['scheme']) . '://' . strtolower($parts['host']);
            if (!empty($parts['port'])) { $candidate .= ':' . (int) $parts['port']; }
            if (strtolower($origin) === $candidate) { return true; }
        }
        return false;
    }

    public function authorize_request($request) {
        $method = strtoupper($request->get_method());
        if ($method === 'OPTIONS' || $method === 'GET') { return true; }
        if ($method !== 'POST') { return new WP_Error('eacm_mcp_method', 'فقط POST برای MCP پشتیبانی می‌شود.', array('status' => 405)); }
        $cfg = $this->config();
        if (!$cfg['enabled']) { return new WP_Error('eacm_mcp_disabled', 'درگاه MCP غیرفعال است.', array('status' => 403)); }
        if (!$cfg['token_hash']) { return new WP_Error('eacm_mcp_no_token', 'ابتدا از پیشخوان وردپرس یک توکن MCP بسازید.', array('status' => 403)); }
        $origin = $request->get_header('origin');
        if ($origin && !$this->origin_is_allowed($origin)) { return new WP_Error('eacm_mcp_origin', 'Origin این درخواست در فهرست مجاز نیست.', array('status' => 403)); }
        $auth = trim((string) $request->get_header('authorization'));
        if (!$auth && isset($_SERVER['HTTP_AUTHORIZATION']) && is_string($_SERVER['HTTP_AUTHORIZATION'])) { $auth = trim((string) wp_unslash($_SERVER['HTTP_AUTHORIZATION'])); }
        if (!$auth && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && is_string($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) { $auth = trim((string) wp_unslash($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])); }
        if (!preg_match('/^Bearer\s+([A-Za-z0-9_\-]+)$/i', $auth, $matches)) {
            return new WP_Error('eacm_mcp_auth', 'هدر Authorization از نوع Bearer لازم است.', array('status' => 401));
        }
        $candidate = hash('sha256', $matches[1]);
        if (!hash_equals($cfg['token_hash'], $candidate)) { return new WP_Error('eacm_mcp_auth', 'توکن MCP معتبر نیست.', array('status' => 401)); }
        $rate_key = 'eacm_mcp_rate_' . substr(hash('sha256', $candidate . '|' . $this->client_ip()), 0, 32);
        $rate = get_transient($rate_key);
        if (!is_array($rate) || empty($rate['since']) || (time() - (int) $rate['since']) >= 60) { $rate = array('since' => time(), 'count' => 0); }
        $rate['count']++;
        set_transient($rate_key, $rate, 60);
        if ($rate['count'] > 120) { return new WP_Error('eacm_mcp_rate_limit', 'سقف ۱۲۰ درخواست در دقیقه برای این توکن پر شده است.', array('status' => 429)); }
        return true;
    }

    private function client_ip() {
        // Used only for rate limiting; never returned to the MCP client or stored in site data.
        $ip = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? (string) wp_unslash($_SERVER['REMOTE_ADDR']) : 'unknown';
        return preg_match('/^[0-9a-fA-F:.]{2,64}$/', $ip) ? $ip : 'unknown';
    }

    public function cors_headers($served, $result, $request, $server) {
        $route = (string) $request->get_route();
        $mcp_routes = array('/' . EACM_REST_NS . '/mcp', '/' . EACM_LEGACY_REST_NS . '/mcp', '/' . EACM_PREVIOUS_REST_NS . '/mcp');
        $is_mcp_route = false;
        foreach ($mcp_routes as $mcp_route) {
            if (strpos($route, $mcp_route) === 0) { $is_mcp_route = true; break; }
        }
        if (!$is_mcp_route) { return $served; }
        $origin = $request->get_header('origin');
        if ($origin && $this->origin_is_allowed($origin)) {
            header('Access-Control-Allow-Origin: ' . esc_url_raw($origin));
            header('Vary: Origin', false);
            header('Access-Control-Allow-Methods: POST, OPTIONS');
            header('Access-Control-Allow-Headers: Authorization, Content-Type, MCP-Protocol-Version');
            header('Access-Control-Max-Age: 600');
        }
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        return $served;
    }

    private function response($payload, $status = 200) {
        $response = new WP_REST_Response($payload, $status);
        $response->header('Cache-Control', 'no-store, private');
        $response->header('X-Content-Type-Options', 'nosniff');
        return $response;
    }

    private function rpc_error($id, $code, $message, $status = 200) {
        return $this->response(array('jsonrpc' => '2.0', 'id' => $id, 'error' => array('code' => (int) $code, 'message' => (string) $message)), $status);
    }

    public function handle_request($request) {
        $method = strtoupper($request->get_method());
        if ($method === 'GET') {
            return $this->response(array('error' => 'MCP Streamable HTTP endpoint does not provide a standalone GET/SSE stream. Send JSON-RPC requests by POST.'), 405);
        }
        if ($method === 'OPTIONS') { return $this->response(null, 204); }
        if ($method !== 'POST') { return $this->response(array('error' => 'Method not allowed'), 405); }
        $body = $request->get_json_params();
        if (!is_array($body) || !isset($body['jsonrpc']) || $body['jsonrpc'] !== '2.0' || empty($body['method']) || !is_string($body['method'])) {
            return $this->rpc_error(isset($body['id']) ? $body['id'] : null, -32600, 'Invalid JSON-RPC request.', 400);
        }
        if (strlen(wp_json_encode($body)) > 1048576) { return $this->rpc_error(isset($body['id']) ? $body['id'] : null, -32600, 'Request body exceeds 1 MB.', 413); }
        $id = array_key_exists('id', $body) ? $body['id'] : null;
        $method_name = $body['method'];
        $params = isset($body['params']) && is_array($body['params']) ? $body['params'] : array();

        if ($method_name === 'notifications/initialized' || (strpos($method_name, 'notifications/') === 0 && !array_key_exists('id', $body))) {
            return $this->response(null, 202);
        }
        if (!array_key_exists('id', $body)) { return $this->response(null, 202); }

        if ($method_name === 'initialize') {
            $client_version = isset($params['protocolVersion']) ? (string) $params['protocolVersion'] : '2025-03-26';
            $supported = array('2025-03-26', '2025-06-18', '2025-11-25');
            $version = in_array($client_version, $supported, true) ? $client_version : '2025-11-25';
            $result = array(
                'protocolVersion' => $version,
                'capabilities' => array('tools' => array('listChanged' => false), 'resources' => array('subscribe' => false, 'listChanged' => false)),
                'serverInfo' => array('name' => 'eskandari-analytics-connector-for-mcp', 'version' => EACM_VERSION),
                'instructions' => 'Eskandari Analytics Connector for MCP provides authenticated, read-mostly access to public WordPress content, GA4, Search Console (performance, URL index status per coverage state, rich results, sitemaps, HTTPS) and Core Web Vitals (CrUX), and aggregate site events. Index/rich-result figures are rebuilt from URL Inspection results and cover only inspected URLs: check search_console_index_scan(status) for progress first. WooCommerce product and order tools are included only when WooCommerce is active. Customer personal data, WordPress secrets, raw options, user passwords, plugin/theme editing, arbitrary SQL, and shell execution are not exposed. Content write tools are available only when enabled by a site administrator.',
            );
            return $this->response(array('jsonrpc' => '2.0', 'id' => $id, 'result' => $result));
        }
        if ($method_name === 'ping') { return $this->response(array('jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass())); }
        if ($method_name === 'tools/list') {
            return $this->response(array('jsonrpc' => '2.0', 'id' => $id, 'result' => array('tools' => $this->tool_definitions())));
        }
        if ($method_name === 'tools/call') {
            $tool = isset($params['name']) ? sanitize_key($params['name']) : '';
            $args = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : array();
            $known = array_column($this->tool_definitions(), 'name');
            if (!in_array($tool, $known, true)) {
                $result = $this->tool_error('ابزار ناشناخته است یا در تنظیمات فعلی فعال نیست.');
            } else {
                $result = $this->call_tool($tool, $args);
            }
            return $this->response(array('jsonrpc' => '2.0', 'id' => $id, 'result' => $result));
        }
        if ($method_name === 'resources/list') {
            return $this->response(array('jsonrpc' => '2.0', 'id' => $id, 'result' => array('resources' => array(
                array('uri' => home_url('/'), 'name' => 'WordPress site overview', 'description' => 'Basic, non-secret site metadata; use site_overview for details.', 'mimeType' => 'text/uri-list')
            ))));
        }
        if ($method_name === 'resources/read') {
            $uri = isset($params['uri']) ? (string) $params['uri'] : '';
            if ($uri !== home_url('/')) { return $this->rpc_error($id, -32602, 'Unknown resource URI.'); }
            $data = $this->site_overview();
            return $this->response(array('jsonrpc' => '2.0', 'id' => $id, 'result' => array('contents' => array(array('uri' => $uri, 'mimeType' => 'application/json', 'text' => wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT))))));
        }
        return $this->rpc_error($id, -32601, 'Method not found: ' . sanitize_text_field($method_name));
    }

    private function tool_definitions() {
        $any_types = array('type' => 'array', 'items' => array('type' => 'string'));
        $tools = array(
            $this->tool('site_overview', 'Get site title, URL, versions, timezone, theme and available integration status. Does not expose secrets.', array('type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false)),
            $this->tool('site_public_settings', 'Read a small allowlist of non-secret WordPress/WooCommerce site settings. Secrets, admin email, arbitrary options and credentials are never returned.', array('type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false)),
            $this->tool('site_navigation_menus', 'List public navigation menus and their menu items, titles, destinations and hierarchy.', array('type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false)),
            $this->tool('content_search', 'Search published WordPress posts/pages/products by title or content. Draft/private content is included only when explicitly enabled in plugin settings.', array('type' => 'object', 'properties' => array('query' => array('type' => 'string', 'description' => 'Words to search'), 'post_type' => array('type' => 'string', 'description' => 'Use any, post, page, product, or a public custom post type listed by site_overview.', 'default' => 'any'), 'status' => array('type' => 'string', 'enum' => array('publish','draft','private'), 'default' => 'publish'), 'limit' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 30, 'default' => 10), 'page' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 1)), 'required' => array('query'), 'additionalProperties' => false)),
            $this->tool('content_list', 'List recent WordPress posts or pages with title, status, dates, permalink and excerpt. Product type is accepted when WooCommerce is active.', array('type' => 'object', 'properties' => array('post_type' => array('type' => 'string', 'description' => 'Use a public post type such as post, page, product, or a public custom post type listed by site_overview.', 'default' => 'post'), 'status' => array('type' => 'string', 'enum' => array('publish','draft','private'), 'default' => 'publish'), 'limit' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 30, 'default' => 10), 'page' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 1)), 'additionalProperties' => false)),
            $this->tool('content_get', 'Get the full content of a WordPress post/page by ID, plus categories/tags. Does not reveal private metadata or secrets.', array('type' => 'object', 'properties' => array('post_id' => array('type' => 'integer', 'minimum' => 1)), 'required' => array('post_id'), 'additionalProperties' => false)),
            $this->tool('site_taxonomy_terms', 'List public taxonomy terms such as categories, tags, product categories and custom public taxonomies.', array('type' => 'object', 'properties' => array('taxonomy' => array('type' => 'string', 'description' => 'Taxonomy name listed by site_overview or a public WordPress taxonomy.'), 'search' => array('type' => 'string', 'default' => ''), 'limit' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50), 'page' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 1)), 'required' => array('taxonomy'), 'additionalProperties' => false)),
            $this->tool('analytics_ga4_report', 'Run a bounded read-only Google Analytics 4 report. Dimensions and metrics are allowlisted; date range is limited to 485 days (~16 months).', array('type' => 'object', 'properties' => array('date_from' => array('type' => 'string', 'format' => 'date'), 'date_to' => array('type' => 'string', 'format' => 'date'), 'dimensions' => array('type' => 'array', 'items' => array('type' => 'string', 'enum' => array('date','sessionDefaultChannelGroup','sessionSourceMedium','landingPage','pagePath','pageTitle','eventName','deviceCategory','country')), 'minItems' => 1, 'maxItems' => 2, 'default' => array('date')), 'metrics' => array('type' => 'array', 'items' => array('type' => 'string', 'enum' => array('sessions','activeUsers','newUsers','screenPageViews','engagedSessions','engagementRate','bounceRate','keyEvents','eventCount','averageSessionDuration','totalRevenue','eventValue')), 'minItems' => 1, 'maxItems' => 6, 'default' => array('sessions','activeUsers','screenPageViews')), 'limit' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 250, 'default' => 100)), 'additionalProperties' => false)),
            $this->tool('search_console_report', 'Run a read-only Search Console performance report with clicks, impressions, CTR and average position. Supports search types (web, image, video, news, discover, googleNews), fresh data and page/query filters. The searchAppearance dimension (rich-result / product-snippet / FAQ appearances) must be requested alone. Date range is limited to 485 days (~16 months).', array('type' => 'object', 'properties' => array('date_from' => array('type' => 'string', 'format' => 'date'), 'date_to' => array('type' => 'string', 'format' => 'date'), 'dimensions' => array('type' => 'array', 'items' => array('type' => 'string', 'enum' => array('date','query','page','country','device','searchAppearance')), 'minItems' => 1, 'maxItems' => 2, 'default' => array('query')), 'search_type' => array('type' => 'string', 'enum' => array('web','image','video','news','discover','googleNews'), 'default' => 'web'), 'data_state' => array('type' => 'string', 'enum' => array('final','all'), 'default' => 'final', 'description' => 'Use all to include the latest not-yet-final days.'), 'page_contains' => array('type' => 'string', 'description' => 'Only URLs containing this text'), 'query_contains' => array('type' => 'string', 'description' => 'Only queries containing this text'), 'limit' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 100)), 'additionalProperties' => false)),
            $this->tool('search_console_index_summary', 'Rebuilt equivalent of the Search Console "Pages" (indexing) report from stored URL Inspection results: counts per coverage state (e.g. Crawled - currently not indexed, Discovered - currently not indexed, Not found (404), Soft 404, Page with redirect, Duplicate..., noindex, robots.txt, Server error 5xx), sample URLs per state, page fetch / robots / indexing states, canonical mismatches, sitemap cross-check, crawl freshness, rich results and HTTPS indicators. Covers only URLs inspected so far; see queue progress in the result.', array('type' => 'object', 'properties' => array('samples' => array('type' => 'integer', 'minimum' => 0, 'maximum' => 20, 'default' => 5)), 'additionalProperties' => false)),
            $this->tool('search_console_index_urls', 'List inspected URLs with their index status, filtered by coverage_state text (e.g. "Crawled - currently not indexed", "404", "Duplicate"), verdict (PASS/NEUTRAL/FAIL), sitemap membership, rich result type (e.g. "Product snippets") or url text.', array('type' => 'object', 'properties' => array('coverage_state' => array('type' => 'string'), 'verdict' => array('type' => 'string', 'enum' => array('PASS','NEUTRAL','FAIL','PARTIAL','VERDICT_UNSPECIFIED')), 'in_sitemap' => array('type' => 'boolean'), 'rich_type' => array('type' => 'string'), 'rich_errors_only' => array('type' => 'boolean'), 'url_contains' => array('type' => 'string'), 'limit' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 250, 'default' => 50), 'page' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 1)), 'additionalProperties' => false)),
            $this->tool('search_console_index_scan', 'Drive the URL Inspection scan. action=status shows queue progress and today\'s quota; action=sync collects URLs from sitemaps, Search Console pages and published WordPress content into the queue; action=process inspects up to max_urls queued URLs (never inspected first, then stale ones). Google allows about 2000 inspections per day per property. Call process repeatedly until pending is 0.', array('type' => 'object', 'properties' => array('action' => array('type' => 'string', 'enum' => array('status','sync','process'), 'default' => 'status'), 'max_urls' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 25, 'default' => 15), 'ttl_days' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 60, 'default' => 7, 'description' => 'Re-inspect URLs older than this many days.')), 'additionalProperties' => false)),
            $this->tool('search_console_inspect_url', 'Inspect one URL live with the URL Inspection API: index verdict, coverage state, canonical chosen by Google vs declared, last crawl, robots/fetch state and detected rich results (Product snippets, Merchant listings, Breadcrumbs, FAQ...) with errors and warnings.', array('type' => 'object', 'properties' => array('url' => array('type' => 'string', 'format' => 'uri')), 'required' => array('url'), 'additionalProperties' => false)),
            $this->tool('search_console_rich_results_summary', 'Rich results (Product snippets, Merchant listings, Breadcrumbs, FAQ, Review snippets...) aggregated from inspected URLs: URLs, valid items, items with errors/warnings and the most common issues per type.', array('type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false)),
            $this->tool('search_console_sitemaps', 'Sitemaps submitted in Search Console with errors, warnings, last download time and submitted counts.', array('type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false)),
            $this->tool('search_console_properties', 'List Search Console properties available to the connected Google account and check that the configured property matches one of them.', array('type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false)),
            $this->tool('search_console_https_report', 'HTTPS health: valid certificate, HTTP to HTTPS redirect, HSTS header, plus http:// URLs / canonicals / sitemap entries found among inspected URLs.', array('type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false)),
            $this->tool('search_console_core_web_vitals', 'Core Web Vitals from the Chrome UX Report (real-user field data, same source Search Console uses): LCP, INP, CLS, FCP, TTFB at the 75th percentile with good / needs improvement / poor status for the origin (phone + desktop) and optionally top pages. Requires a Google API key with Chrome UX Report API enabled.', array('type' => 'object', 'properties' => array('include_pages' => array('type' => 'boolean', 'default' => true), 'pages_limit' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'default' => 10)), 'additionalProperties' => false)),
            $this->tool('site_events_report', 'Summarize locally tracked call, inquiry, WhatsApp and form-attempt events by date/type/page without session identifiers.', array('type' => 'object', 'properties' => array('date_from' => array('type' => 'string', 'format' => 'date'), 'date_to' => array('type' => 'string', 'format' => 'date'), 'limit' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 250, 'default' => 100)), 'additionalProperties' => false)),
        );
        if (class_exists('WooCommerce')) {
            $tools[] = $this->tool('woocommerce_products_search', 'Search WooCommerce products and return public product information, descriptions, prices, stock status and categories.', array('type' => 'object', 'properties' => array('query' => array('type' => 'string', 'default' => ''), 'status' => array('type' => 'string', 'enum' => array('publish','draft','private'), 'default' => 'publish'), 'limit' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 30, 'default' => 10), 'page' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 1)), 'additionalProperties' => false));
            $tools[] = $this->tool('woocommerce_product_get', 'Get full details for one WooCommerce product by ID.', array('type' => 'object', 'properties' => array('product_id' => array('type' => 'integer', 'minimum' => 1)), 'required' => array('product_id'), 'additionalProperties' => false));
            $tools[] = $this->tool('woocommerce_orders_summary', 'Summarize orders in a date range without customer names, contact details, addresses, or IPs.', array('type' => 'object', 'properties' => array('date_from' => array('type' => 'string', 'format' => 'date'), 'date_to' => array('type' => 'string', 'format' => 'date')), 'additionalProperties' => false));
            $tools[] = $this->tool('woocommerce_orders_list', 'List recent orders with IDs, status, totals, line items and dates. Customer personal data is always excluded.', array('type' => 'object', 'properties' => array('date_from' => array('type' => 'string', 'format' => 'date'), 'date_to' => array('type' => 'string', 'format' => 'date'), 'status' => array('type' => 'string', 'enum' => array('any','pending','processing','on-hold','completed','cancelled','refunded','failed'), 'default' => 'any'), 'limit' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20)), 'additionalProperties' => false));
        }
        $cfg = $this->config();
        if ($cfg['write_enabled']) {
            $tools[] = $this->tool('content_create_draft', 'Create a new draft post or page. It is never published automatically.', array('type' => 'object', 'properties' => array('post_type' => array('type' => 'string', 'enum' => array('post','page')), 'title' => array('type' => 'string', 'minLength' => 1, 'maxLength' => 200), 'content' => array('type' => 'string'), 'excerpt' => array('type' => 'string')), 'required' => array('post_type','title'), 'additionalProperties' => false));
            $tools[] = $this->tool('content_update_draft', 'Update the title/content/excerpt of an existing draft post or page. Published content cannot be edited through this tool.', array('type' => 'object', 'properties' => array('post_id' => array('type' => 'integer', 'minimum' => 1), 'title' => array('type' => 'string', 'maxLength' => 200), 'content' => array('type' => 'string'), 'excerpt' => array('type' => 'string')), 'required' => array('post_id'), 'additionalProperties' => false));
            if (class_exists('WooCommerce')) {
                $tools[] = $this->tool('woocommerce_update_product_content', 'Update a product title/long description/short description only. Price, stock, orders, and publication status cannot be changed by this tool.', array('type' => 'object', 'properties' => array('product_id' => array('type' => 'integer', 'minimum' => 1), 'name' => array('type' => 'string', 'maxLength' => 200), 'description' => array('type' => 'string'), 'short_description' => array('type' => 'string')), 'required' => array('product_id'), 'additionalProperties' => false));
            }
        }
        return $tools;
    }

    private function tool($name, $description, $schema) {
        return array('name' => $name, 'description' => $description, 'inputSchema' => $schema);
    }

    private function tool_error($message, $extra = array()) {
        $data = array_merge(array('error' => (string) $message), $extra);
        return array('content' => array(array('type' => 'text', 'text' => wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT))), 'structuredContent' => $data, 'isError' => true);
    }

    private function tool_success($data) {
        return array('content' => array(array('type' => 'text', 'text' => wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT))), 'structuredContent' => $data, 'isError' => false);
    }

    private function call_tool($name, $args) {
        try {
            switch ($name) {
                case 'site_overview': return $this->tool_success($this->site_overview());
                case 'site_public_settings': return $this->tool_success($this->public_settings());
                case 'site_navigation_menus': return $this->tool_success($this->navigation_menus());
                case 'content_search': return $this->tool_success($this->content_query($args, true));
                case 'content_list': return $this->tool_success($this->content_query($args, false));
                case 'content_get': return $this->tool_success($this->content_get(absint(isset($args['post_id']) ? $args['post_id'] : 0)));
                case 'site_taxonomy_terms': return $this->tool_success($this->taxonomy_terms($args));
                case 'woocommerce_products_search': return $this->tool_success($this->products_query($args));
                case 'woocommerce_product_get': return $this->tool_success($this->product_get(absint(isset($args['product_id']) ? $args['product_id'] : 0)));
                case 'woocommerce_orders_summary': return $this->tool_success($this->orders_summary($args));
                case 'woocommerce_orders_list': return $this->tool_success($this->orders_list($args));
                case 'analytics_ga4_report': return $this->tool_success($this->ga4_report($args));
                case 'search_console_report': return $this->tool_success($this->gsc_report($args));
                case 'search_console_index_summary': return $this->index_tool('summary', $args);
                case 'search_console_index_urls': return $this->index_tool('urls', $args);
                case 'search_console_index_scan': return $this->index_tool('scan', $args);
                case 'search_console_inspect_url': return $this->index_tool('inspect', $args);
                case 'search_console_rich_results_summary': return $this->index_tool('rich', $args);
                case 'search_console_sitemaps': return $this->index_tool('sitemaps', $args);
                case 'search_console_properties': return $this->index_tool('properties', $args);
                case 'search_console_https_report': return $this->index_tool('https', $args);
                case 'search_console_core_web_vitals': return $this->index_tool('cwv', $args);
                case 'site_events_report': return $this->tool_success($this->events_report($args));
                case 'content_create_draft': return $this->tool_success($this->create_draft($args));
                case 'content_update_draft': return $this->tool_success($this->update_draft($args));
                case 'woocommerce_update_product_content': return $this->tool_success($this->update_product_content($args));
            }
        } catch (Throwable $e) {
            EACM_Security::log('mcp', 'error', 'Unhandled MCP tool error in ' . sanitize_key($name) . ': ' . $e->getMessage());
            return $this->tool_error('خطای داخلی هنگام اجرای ابزار. جزئیات فنی فقط در گزارش مدیریتی ثبت شد.');
        }
        return $this->tool_error('ابزار پیاده‌سازی نشده است.');
    }

    private function site_overview() {
        $theme = wp_get_theme();
        $types = array();
        foreach (get_post_types(array('public' => true), 'objects') as $key => $type) {
            // Advertise only content types that the MCP readers can actually serve.
            if (!$this->post_type_allowed($key)) { continue; }
            $types[] = array('name' => $key, 'label' => $type->label);
        }
        $cfg = $this->config();
        return array(
            'site_name' => get_bloginfo('name'),
            'description' => get_bloginfo('description'),
            'site_url' => home_url('/'),
            'wordpress_url' => site_url('/'),
            'locale' => get_locale(),
            'timezone' => wp_timezone_string(),
            'wordpress_version' => get_bloginfo('version'),
            'php_version' => PHP_VERSION,
            'theme' => array('name' => $theme->get('Name'), 'version' => $theme->get('Version')),
            'woocommerce' => array('active' => class_exists('WooCommerce'), 'version' => defined('WC_VERSION') ? WC_VERSION : null),
            'google' => array('oauth_connected' => $this->google->is_connected(), 'ga4_property_configured' => !empty(EACM_Security::settings()['ga4_property_id']), 'search_console_property_configured' => !empty(EACM_Security::settings()['gsc_site_url'])),
            'mcp' => array('read_enabled' => $cfg['enabled'], 'draft_private_read_enabled' => $cfg['private_read'], 'content_write_enabled' => $cfg['write_enabled']),
            'public_post_types' => $types,
            'personal_data_policy' => 'Customer names, emails, phone numbers, postal addresses, IP addresses, password hashes, raw WordPress options and plugin secrets are not exposed by MCP tools.',
        );
    }

    private function public_settings() {
        $keys = array('blogname','blogdescription','home','siteurl','timezone_string','gmt_offset','date_format','time_format','permalink_structure','show_on_front','page_on_front','page_for_posts','posts_per_page','default_ping_status','default_comment_status','comment_registration','comment_moderation','require_name_email','blog_public');
        $out = array();
        foreach ($keys as $key) {
            $value = get_option($key, null);
            if ($value !== null) { $out[$key] = is_scalar($value) ? $value : null; }
        }
        if (class_exists('WooCommerce')) {
            $wc_keys = array('woocommerce_currency','woocommerce_price_num_decimals','woocommerce_currency_pos','woocommerce_enable_reviews','woocommerce_manage_stock','woocommerce_stock_format','woocommerce_shop_page_id','woocommerce_cart_page_id','woocommerce_checkout_page_id','woocommerce_myaccount_page_id');
            foreach ($wc_keys as $key) {
                $value = get_option($key, null);
                if ($value !== null) { $out[$key] = is_scalar($value) ? $value : null; }
            }
        }
        return array('settings' => $out, 'excluded' => array('admin_email','user_email','passwords','secrets','API keys','arbitrary WordPress options'), 'note' => 'Only a deliberate allowlist of non-secret settings is exposed.');
    }

    private function navigation_menus() {
        if (!function_exists('wp_get_nav_menus') || !function_exists('wp_get_nav_menu_items')) { return array('menus' => array()); }
        $locations = get_nav_menu_locations();
        $location_by_menu = array();
        foreach ((array) $locations as $location => $menu_id) { $location_by_menu[(int) $menu_id][] = (string) $location; }
        $menus = array();
        foreach (wp_get_nav_menus() as $menu) {
            $items_out = array();
            $items = wp_get_nav_menu_items($menu->term_id, array('update_post_term_cache' => false));
            foreach ((array) $items as $item) {
                $items_out[] = array('id' => (int) $item->ID, 'title' => wp_strip_all_tags($item->title), 'url' => (string) $item->url, 'parent_id' => (int) $item->menu_item_parent, 'type' => isset($item->type) ? (string) $item->type : '', 'object' => isset($item->object) ? (string) $item->object : '', 'object_id' => isset($item->object_id) ? (int) $item->object_id : 0, 'target' => isset($item->target) ? (string) $item->target : '');
            }
            $menus[] = array('id' => (int) $menu->term_id, 'name' => $menu->name, 'slug' => $menu->slug, 'locations' => isset($location_by_menu[(int) $menu->term_id]) ? $location_by_menu[(int) $menu->term_id] : array(), 'items' => $items_out);
        }
        return array('menus' => $menus, 'count' => count($menus));
    }

    private function bounded_int($value, $default, $min, $max) {
        $n = is_numeric($value) ? (int) $value : $default;
        return max($min, min($max, $n));
    }

    private function post_type_allowed($type) {
        $type = sanitize_key($type);
        $blocked = array('attachment','revision','nav_menu_item','shop_order','shop_order_refund','shop_coupon','wp_block','wp_template','wp_template_part','wp_navigation','custom_css','customize_changeset','wp_global_styles','wp_font_family','wp_font_face','user_request');
        if ($type === '' || $type === 'any' || in_array($type, $blocked, true)) { return false; }
        if ($type === 'product' && !class_exists('WooCommerce')) { return false; }
        $obj = get_post_type_object($type);
        return $obj && !empty($obj->public) && !in_array($type, $blocked, true);
    }

    private function allowed_status($status) {
        $cfg = $this->config();
        if ($status === 'publish') { return true; }
        return $cfg['private_read'] && in_array($status, array('draft','private'), true);
    }

    private function content_query($args, $search) {
        $type = isset($args['post_type']) ? sanitize_key($args['post_type']) : ($search ? 'any' : 'post');
        $status = isset($args['status']) ? sanitize_key($args['status']) : 'publish';
        $limit = $this->bounded_int(isset($args['limit']) ? $args['limit'] : 10, 10, 1, 30);
        $page = $this->bounded_int(isset($args['page']) ? $args['page'] : 1, 1, 1, 100);
        if (!$this->allowed_status($status)) { return array('error' => 'خواندن پیش‌نویس/محتوای خصوصی در تنظیمات MCP فعال نیست.'); }
        if ($type === 'any') {
            $types = array_values(array_filter(get_post_types(array('public' => true), 'names'), function($candidate) { return $this->post_type_allowed($candidate); }));
        } else { if (!$this->post_type_allowed($type)) { return array('error' => 'نوع محتوای درخواستی عمومی نیست یا در MCP مجاز نشده است.'); } $types = array($type); }
        $query_args = array('post_type' => $types, 'post_status' => $status, 'posts_per_page' => $limit, 'paged' => $page, 'orderby' => 'modified', 'order' => 'DESC', 'no_found_rows' => false, 'suppress_filters' => false);
        if ($search) { $query_args['s'] = sanitize_text_field(isset($args['query']) ? $args['query'] : ''); if ($query_args['s'] === '') { return array('error' => 'عبارت جست‌وجو خالی است.'); } }
        $q = new WP_Query($query_args);
        $items = array();
        foreach ($q->posts as $post) { $items[] = $this->post_summary($post); }
        return array('items' => $items, 'count' => count($items), 'total' => (int) $q->found_posts, 'page' => $page, 'limit' => $limit, 'truncated' => ((int) $q->found_posts > $page * $limit));
    }

    private function post_summary($post) {
        return array('id' => (int) $post->ID, 'type' => $post->post_type, 'title' => get_the_title($post), 'slug' => $post->post_name, 'status' => $post->post_status, 'url' => get_permalink($post), 'date_gmt' => get_gmt_from_date($post->post_date), 'modified_gmt' => get_gmt_from_date($post->post_modified), 'excerpt' => wp_trim_words(wp_strip_all_tags($post->post_excerpt ? $post->post_excerpt : $post->post_content), 45, '…'));
    }

    private function content_get($post_id) {
        if (!$post_id) { return array('error' => 'post_id معتبر لازم است.'); }
        $post = get_post($post_id);
        if (!$post || !$this->post_type_allowed($post->post_type) || $post->post_type === 'product') { return array('error' => 'محتوای عمومی از نوع نوشته/برگه یا نوع محتوای عمومی مجاز پیدا نشد. برای محصولات از ابزارهای ووکامرس استفاده کنید.'); }
        if (!$this->allowed_status($post->post_status)) { return array('error' => 'محتوا منتشر نشده یا خصوصی است و دسترسی آن فعال نیست.'); }
        $terms = array();
        foreach (get_object_taxonomies($post->post_type, 'names') as $tax) {
            $tax_terms = wp_get_post_terms($post_id, $tax, array('fields' => 'names'));
            if (!is_wp_error($tax_terms) && $tax_terms) { $terms[$tax] = $tax_terms; }
        }
        return array('id' => (int) $post->ID, 'type' => $post->post_type, 'title' => get_the_title($post), 'slug' => $post->post_name, 'status' => $post->post_status, 'url' => get_permalink($post), 'date_gmt' => get_gmt_from_date($post->post_date), 'modified_gmt' => get_gmt_from_date($post->post_modified), 'excerpt' => $post->post_excerpt, 'content_html' => $post->post_content, 'terms' => $terms, 'seo' => $this->seo_data($post_id));
    }

    private function taxonomy_terms($args) {
        $taxonomy = isset($args['taxonomy']) ? sanitize_key($args['taxonomy']) : '';
        $obj = $taxonomy ? get_taxonomy($taxonomy) : false;
        if (!$obj || empty($obj->public) || empty($obj->show_ui)) { return array('error' => 'Taxonomy عمومی و مجاز پیدا نشد.'); }
        $limit = $this->bounded_int(isset($args['limit']) ? $args['limit'] : 50, 50, 1, 100);
        $page = $this->bounded_int(isset($args['page']) ? $args['page'] : 1, 1, 1, 100);
        $query = array('taxonomy' => $taxonomy, 'hide_empty' => false, 'number' => $limit, 'offset' => ($page - 1) * $limit, 'orderby' => 'name', 'order' => 'ASC');
        if (!empty($args['search'])) { $query['search'] = sanitize_text_field($args['search']); }
        $terms = get_terms($query);
        if (is_wp_error($terms)) { return array('error' => $terms->get_error_message()); }
        $items = array();
        foreach ($terms as $term) { $items[] = array('id' => (int) $term->term_id, 'name' => $term->name, 'slug' => $term->slug, 'taxonomy' => $taxonomy, 'description' => wp_strip_all_tags($term->description), 'count' => (int) $term->count, 'url' => get_term_link($term)); }
        return array('taxonomy' => $taxonomy, 'items' => $items, 'count' => count($items), 'page' => $page, 'limit' => $limit);
    }

    private function products_query($args) {
        if (!function_exists('wc_get_products')) { return array('error' => 'WooCommerce فعال نیست.'); }
        $status = isset($args['status']) ? sanitize_key($args['status']) : 'publish';
        if (!$this->allowed_status($status)) { return array('error' => 'خواندن پیش‌نویس/محصول خصوصی در تنظیمات MCP فعال نیست.'); }
        $limit = $this->bounded_int(isset($args['limit']) ? $args['limit'] : 10, 10, 1, 30);
        $page = $this->bounded_int(isset($args['page']) ? $args['page'] : 1, 1, 1, 100);
        $products = wc_get_products(array('status' => $status, 'limit' => $limit, 'page' => $page, 'paginate' => true, 'return' => 'objects', 'orderby' => 'modified', 'order' => 'DESC', 's' => sanitize_text_field(isset($args['query']) ? $args['query'] : '')));
        $items = array();
        $rows = (is_object($products) && isset($products->products)) ? $products->products : $products;
        foreach ((array) $rows as $product) { if ($product instanceof WC_Product) { $items[] = $this->product_data($product, false); } }
        return array('items' => $items, 'count' => count($items), 'total' => is_object($products) && isset($products->total) ? (int) $products->total : count($items), 'page' => $page, 'limit' => $limit);
    }

    private function product_get($id) {
        if (!$id || !function_exists('wc_get_product')) { return array('error' => 'شناسه محصول معتبر نیست یا WooCommerce فعال نیست.'); }
        $product = wc_get_product($id);
        if (!$product) { return array('error' => 'محصول پیدا نشد.'); }
        if ($product->get_status() !== 'publish' && !$this->config()['private_read']) { return array('error' => 'محصول منتشرنشده است و دسترسی آن فعال نیست.'); }
        return $this->product_data($product, true);
    }

    private function product_data($p, $full) {
        $categories = array();
        foreach ($p->get_category_ids() as $cat_id) { $term = get_term($cat_id, 'product_cat'); if ($term && !is_wp_error($term)) { $categories[] = array('id' => (int) $term->term_id, 'name' => $term->name, 'slug' => $term->slug); } }
        $data = array('id' => (int) $p->get_id(), 'type' => $p->get_type(), 'name' => $p->get_name(), 'slug' => $p->get_slug(), 'status' => $p->get_status(), 'sku' => $p->get_sku(), 'permalink' => get_permalink($p->get_id()), 'price' => $p->get_price(), 'regular_price' => $p->get_regular_price(), 'sale_price' => $p->get_sale_price(), 'currency' => get_woocommerce_currency(), 'stock_status' => $p->get_stock_status(), 'manage_stock' => $p->get_manage_stock(), 'stock_quantity' => $p->get_manage_stock() ? $p->get_stock_quantity() : null, 'categories' => $categories, 'modified_gmt' => $p->get_date_modified() ? $p->get_date_modified()->date('c') : null);
        if ($full) { $data['description_html'] = $p->get_description(); $data['short_description_html'] = $p->get_short_description(); $data['seo'] = $this->seo_data($p->get_id()); $data['attributes'] = array(); foreach ($p->get_attributes() as $attribute) { if (is_a($attribute, 'WC_Product_Attribute')) { $data['attributes'][] = array('name' => wc_attribute_label($attribute->get_name()), 'options' => array_values($attribute->get_options()), 'variation' => (bool) $attribute->get_variation()); } } }
        else { $data['short_description'] = wp_trim_words(wp_strip_all_tags($p->get_short_description()), 35, '…'); }
        return $data;
    }

    private function seo_data($post_id) {
        $keys = array(
            'yoast_title' => '_yoast_wpseo_title',
            'yoast_description' => '_yoast_wpseo_metadesc',
            'yoast_focus_keyword' => '_yoast_wpseo_focuskw',
            'yoast_canonical' => '_yoast_wpseo_canonical',
            'rank_math_title' => 'rank_math_title',
            'rank_math_description' => 'rank_math_description',
            'rank_math_focus_keyword' => 'rank_math_focus_keyword',
            'rank_math_canonical' => 'rank_math_canonical_url',
        );
        $out = array();
        foreach ($keys as $name => $key) {
            $value = get_post_meta($post_id, $key, true);
            if (is_scalar($value) && (string) $value !== '') { $out[$name] = sanitize_text_field((string) $value); }
        }
        return $out;
    }

    private function date_range($args) {
        $to = isset($args['date_to']) && $args['date_to'] !== '' ? (string) $args['date_to'] : gmdate('Y-m-d', time() - DAY_IN_SECONDS);
        $from = isset($args['date_from']) && $args['date_from'] !== '' ? (string) $args['date_from'] : gmdate('Y-m-d', time() - 30 * DAY_IN_SECONDS);
        foreach (array($from, $to) as $date) { $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date); if (!$dt || $dt->format('Y-m-d') !== $date) { return new WP_Error('eacm_mcp_date', 'تاریخ باید با قالب YYYY-MM-DD باشد.'); } }
        if ($from > $to || $to > gmdate('Y-m-d')) { return new WP_Error('eacm_mcp_date_range', 'بازه تاریخ معتبر نیست.'); }
        $span = (int) floor((strtotime($to . ' 00:00:00 UTC') - strtotime($from . ' 00:00:00 UTC')) / DAY_IN_SECONDS);
        if ($span > 484) { return new WP_Error('eacm_mcp_date_range', 'بازه گزارش حداکثر ۴۸۵ روز (حدود ۱۶ ماه، سقف داده سرچ کنسول) است.'); }
        return array('from' => $from, 'to' => $to);
    }

    private function orders_summary($args) {
        if (!function_exists('wc_get_orders')) { return array('error' => 'WooCommerce فعال نیست.'); }
        $range = $this->date_range($args); if (is_wp_error($range)) { return array('error' => $range->get_error_message()); }
        $query = wc_get_orders(array('limit' => 100, 'page' => 1, 'paginate' => true, 'return' => 'objects', 'date_created' => $range['from'] . '...' . $range['to'], 'orderby' => 'date', 'order' => 'DESC'));
        $orders = is_object($query) && isset($query->orders) ? $query->orders : (array) $query;
        $by_status = array(); $gross = 0.0; $refunded = 0.0; $currency = get_woocommerce_currency();
        foreach ($orders as $order) {
            if (!$order instanceof WC_Order) { continue; }
            $status = $order->get_status();
            if (!isset($by_status[$status])) { $by_status[$status] = array('count' => 0, 'total' => 0.0); }
            $by_status[$status]['count']++; $by_status[$status]['total'] += (float) $order->get_total();
            if (in_array($status, array('processing','completed'), true)) { $gross += (float) $order->get_total(); }
            $refunded += (float) $order->get_total_refunded();
        }
        return array('date_from' => $range['from'], 'date_to' => $range['to'], 'currency' => $currency, 'orders_returned' => count($orders), 'total_matching_orders' => is_object($query) && isset($query->total) ? (int) $query->total : count($orders), 'truncated' => is_object($query) && isset($query->total) && (int) $query->total > count($orders), 'by_status' => $by_status, 'processing_completed_gross' => round($gross, 2), 'refunds_on_returned_orders' => round($refunded, 2), 'note' => 'مقادیر بر اساس حداکثر ۱۰۰ سفارش اخیر در بازه محاسبه شده‌اند؛ در صورت truncated=true برای نتیجه کامل، بازه را کوچک‌تر کنید. اطلاعات شخصی مشتریان ارائه نمی‌شود.');
    }

    private function orders_list($args) {
        if (!function_exists('wc_get_orders')) { return array('error' => 'WooCommerce فعال نیست.'); }
        $range = $this->date_range($args); if (is_wp_error($range)) { return array('error' => $range->get_error_message()); }
        $limit = $this->bounded_int(isset($args['limit']) ? $args['limit'] : 20, 20, 1, 50);
        $status = isset($args['status']) ? sanitize_key($args['status']) : 'any';
        $query_args = array('limit' => $limit, 'page' => 1, 'paginate' => true, 'return' => 'objects', 'date_created' => $range['from'] . '...' . $range['to'], 'orderby' => 'date', 'order' => 'DESC');
        if ($status !== 'any') { $query_args['status'] = array('wc-' . $status); }
        $query = wc_get_orders($query_args);
        $orders = is_object($query) && isset($query->orders) ? $query->orders : (array) $query;
        $items = array();
        foreach ($orders as $order) {
            if (!$order instanceof WC_Order) { continue; }
            $line_items = array();
            foreach ($order->get_items() as $item) { $line_items[] = array('product_id' => (int) $item->get_product_id(), 'variation_id' => (int) $item->get_variation_id(), 'name' => $item->get_name(), 'quantity' => (int) $item->get_quantity(), 'subtotal' => (string) $item->get_subtotal(), 'total' => (string) $item->get_total()); }
            $items[] = array('id' => (int) $order->get_id(), 'number' => $order->get_order_number(), 'status' => $order->get_status(), 'date_created' => $order->get_date_created() ? $order->get_date_created()->date('c') : null, 'currency' => $order->get_currency(), 'total' => (string) $order->get_total(), 'total_tax' => (string) $order->get_total_tax(), 'shipping_total' => (string) $order->get_shipping_total(), 'discount_total' => (string) $order->get_discount_total(), 'refunded_total' => (string) $order->get_total_refunded(), 'payment_method' => $order->get_payment_method_title(), 'items' => $line_items);
        }
        return array('items' => $items, 'count' => count($items), 'total_matching_orders' => is_object($query) && isset($query->total) ? (int) $query->total : count($items), 'truncated' => is_object($query) && isset($query->total) && (int) $query->total > count($items), 'date_from' => $range['from'], 'date_to' => $range['to'], 'customer_personal_data_included' => false);
    }

    private function ga4_report($args) {
        if (!$this->google->is_connected()) { return array('error' => 'اتصال GA4 و Search Console برقرار نیست.'); }
        $range = $this->date_range($args); if (is_wp_error($range)) { return array('error' => $range->get_error_message()); }
        $dimension_allow = array('date','sessionDefaultChannelGroup','sessionSourceMedium','landingPage','pagePath','pageTitle','eventName','deviceCategory','country');
        $metric_allow = array('sessions','activeUsers','newUsers','screenPageViews','engagedSessions','engagementRate','bounceRate','keyEvents','eventCount','averageSessionDuration','totalRevenue','eventValue');
        $dimensions = isset($args['dimensions']) && is_array($args['dimensions']) ? array_values(array_unique(array_map('sanitize_text_field', $args['dimensions']))) : array('date');
        $metrics = isset($args['metrics']) && is_array($args['metrics']) ? array_values(array_unique(array_map('sanitize_text_field', $args['metrics']))) : array('sessions','activeUsers','screenPageViews');
        if (!$dimensions || count($dimensions) > 2 || array_diff($dimensions, $dimension_allow)) { return array('error' => 'ابعاد GA4 انتخاب‌شده مجاز نیست.'); }
        if (!$metrics || count($metrics) > 6 || array_diff($metrics, $metric_allow)) { return array('error' => 'معیارهای GA4 انتخاب‌شده مجاز نیست.'); }
        $limit = $this->bounded_int(isset($args['limit']) ? $args['limit'] : 100, 100, 1, 250);
        $data = $this->google->run_ga4_report($dimensions, $metrics, $range['from'], $range['to'], $limit);
        if (is_wp_error($data)) { return array('error' => $data->get_error_message(), 'source' => 'ga4'); }
        return array('source' => 'ga4', 'property_id' => isset(EACM_Security::settings()['ga4_property_id']) ? EACM_Security::settings()['ga4_property_id'] : '', 'date_from' => $range['from'], 'date_to' => $range['to'], 'dimensions' => $dimensions, 'metrics' => $metrics, 'rows' => $data['rows'], 'metadata' => $data['metadata']);
    }

    private function gsc_report($args) {
        if (!$this->google->is_connected()) { return array('error' => 'اتصال GA4 و Search Console برقرار نیست.'); }
        $range = $this->date_range($args); if (is_wp_error($range)) { return array('error' => $range->get_error_message()); }
        $allow = array('date','query','page','country','device','searchAppearance');
        $dimensions = isset($args['dimensions']) && is_array($args['dimensions']) ? array_values(array_unique(array_map('sanitize_text_field', $args['dimensions']))) : array('query');
        if (!$dimensions || count($dimensions) > 2 || array_diff($dimensions, $allow)) { return array('error' => 'ابعاد Search Console انتخاب‌شده مجاز نیست.'); }
        if (in_array('searchAppearance', $dimensions, true) && count($dimensions) > 1) { return array('error' => 'بعد searchAppearance را فقط می‌توان به‌تنهایی درخواست کرد.'); }
        $limit = $this->bounded_int(isset($args['limit']) ? $args['limit'] : 100, 100, 1, 1000);
        $opts = array();
        if (!empty($args['search_type'])) { $opts['searchType'] = sanitize_text_field($args['search_type']); }
        if (!empty($args['data_state'])) { $opts['dataState'] = sanitize_text_field($args['data_state']); }
        $filters = array();
        if (!empty($args['page_contains'])) { $filters[] = array('page', 'contains', sanitize_text_field($args['page_contains'])); }
        if (!empty($args['query_contains'])) { $filters[] = array('query', 'contains', sanitize_text_field($args['query_contains'])); }
        if ($filters) { $opts['filters'] = $filters; }
        $data = $this->google->run_gsc_query($dimensions, $range['from'], $range['to'], $limit, $opts);
        if (is_wp_error($data)) { return array('error' => $data->get_error_message(), 'source' => 'search_console'); }
        $settings = EACM_Security::settings();
        return array('source' => 'search_console', 'property' => isset($settings['gsc_site_url']) ? $settings['gsc_site_url'] : '', 'date_from' => $range['from'], 'date_to' => $range['to'], 'dimensions' => $dimensions, 'rows' => $data['rows'], 'metadata' => $data['metadata']);
    }

    private function index_tool($which, $args) {
        if (!$this->index) { return $this->tool_error('ماژول گزارش ایندکس در دسترس نیست.'); }
        if (!$this->google->is_connected()) { return $this->tool_error('اتصال GA4 و Search Console برقرار نیست.'); }
        switch ($which) {
            case 'summary': return $this->tool_success($this->index->summary($this->bounded_int(isset($args['samples']) ? $args['samples'] : 5, 5, 0, 20)));
            case 'urls': return $this->tool_success($this->index->urls($args));
            case 'rich': return $this->tool_success($this->index->rich_summary());
            case 'scan':
                $action = isset($args['action']) ? sanitize_key($args['action']) : 'status';
                $ttl = $this->bounded_int(isset($args['ttl_days']) ? $args['ttl_days'] : 7, 7, 1, 60);
                if ($action === 'sync') { $r = $this->index->sync_queue(true, true); }
                elseif ($action === 'process') { $r = $this->index->process_batch($this->bounded_int(isset($args['max_urls']) ? $args['max_urls'] : 15, 15, 1, 25), $ttl, 20); }
                else { $sum = $this->index->summary(0); $r = array('queue' => $sum['queue'], 'pending' => $this->index->pending_count($ttl)); }
                if (is_wp_error($r)) { return $this->tool_error($r->get_error_message()); }
                return $this->tool_success($r);
            case 'inspect':
                $r = $this->index->inspect_now(isset($args['url']) ? (string) $args['url'] : '');
                if (is_wp_error($r)) { return $this->tool_error($r->get_error_message()); }
                return $this->tool_success($r);
            case 'sitemaps': $r = $this->index->sitemaps_report(); break;
            case 'properties': $r = $this->index->properties_report(); break;
            case 'https': $r = $this->index->https_report(); break;
            case 'cwv': $r = $this->index->cwv_report(!isset($args['include_pages']) || !empty($args['include_pages']), $this->bounded_int(isset($args['pages_limit']) ? $args['pages_limit'] : 10, 10, 1, 20)); break;
            default: return $this->tool_error('ابزار ناشناخته است.');
        }
        if (is_wp_error($r)) { return $this->tool_error($r->get_error_message()); }
        return $this->tool_success($r);
    }

    private function events_report($args) {
        global $wpdb;
        $range = $this->date_range($args); if (is_wp_error($range)) { return array('error' => $range->get_error_message()); }
        $limit = $this->bounded_int(isset($args['limit']) ? $args['limit'] : 100, 100, 1, 250);
        $table = $wpdb->prefix . 'eacm_events';
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($exists !== $table) { return array('items' => array(), 'count' => 0, 'note' => 'جدول رویدادها موجود نیست.'); }
        $sql = $wpdb->prepare("SELECT event_date, event_type, page_path, product_id, COUNT(*) AS event_count FROM %i WHERE event_date >= %s AND event_date <= %s GROUP BY event_date, event_type, page_path, product_id ORDER BY event_date DESC, event_count DESC LIMIT %d", $table, $range['from'], $range['to'], $limit);
        $rows = $wpdb->get_results($sql, ARRAY_A);
        return array('date_from' => $range['from'], 'date_to' => $range['to'], 'items' => $rows ? $rows : array(), 'count' => $rows ? count($rows) : 0, 'truncated' => $rows && count($rows) >= $limit, 'personal_data_included' => false);
    }

    private function create_draft($args) {
        if (!$this->config()['write_enabled']) { return array('error' => 'ابزارهای نوشتن در تنظیمات MCP غیرفعال‌اند.'); }
        $type = isset($args['post_type']) ? sanitize_key($args['post_type']) : '';
        $title = isset($args['title']) ? sanitize_text_field($args['title']) : '';
        if (!in_array($type, array('post','page'), true) || $title === '') { return array('error' => 'نوع نوشته یا عنوان معتبر نیست.'); }
        $id = wp_insert_post(array('post_type' => $type, 'post_status' => 'draft', 'post_title' => $title, 'post_content' => isset($args['content']) ? wp_kses_post($args['content']) : '', 'post_excerpt' => isset($args['excerpt']) ? sanitize_textarea_field($args['excerpt']) : ''), true);
        if (is_wp_error($id)) { return array('error' => $id->get_error_message()); }
        EACM_Security::log('mcp', 'success', 'A draft ' . $type . ' was created via MCP (ID ' . (int) $id . ').');
        return array('created' => true, 'post' => $this->post_summary(get_post($id)));
    }

    private function update_draft($args) {
        if (!$this->config()['write_enabled']) { return array('error' => 'ابزارهای نوشتن در تنظیمات MCP غیرفعال‌اند.'); }
        $id = absint(isset($args['post_id']) ? $args['post_id'] : 0);
        $post = get_post($id);
        if (!$post || !in_array($post->post_type, array('post','page'), true) || $post->post_status !== 'draft') { return array('error' => 'فقط پیش‌نویس موجود از نوع نوشته یا برگه قابل ویرایش است.'); }
        $update = array('ID' => $id);
        if (isset($args['title'])) { $update['post_title'] = sanitize_text_field($args['title']); }
        if (isset($args['content'])) { $update['post_content'] = wp_kses_post($args['content']); }
        if (isset($args['excerpt'])) { $update['post_excerpt'] = sanitize_textarea_field($args['excerpt']); }
        $result = wp_update_post($update, true);
        if (is_wp_error($result)) { return array('error' => $result->get_error_message()); }
        EACM_Security::log('mcp', 'success', 'A draft was updated via MCP (ID ' . $id . ').');
        return array('updated' => true, 'post' => $this->post_summary(get_post($id)));
    }

    private function update_product_content($args) {
        if (!$this->config()['write_enabled']) { return array('error' => 'ابزارهای نوشتن در تنظیمات MCP غیرفعال‌اند.'); }
        if (!function_exists('wc_get_product')) { return array('error' => 'WooCommerce فعال نیست.'); }
        $id = absint(isset($args['product_id']) ? $args['product_id'] : 0);
        $p = wc_get_product($id);
        if (!$p) { return array('error' => 'محصول پیدا نشد.'); }
        if (isset($args['name'])) { $p->set_name(sanitize_text_field($args['name'])); }
        if (isset($args['description'])) { $p->set_description(wp_kses_post($args['description'])); }
        if (isset($args['short_description'])) { $p->set_short_description(wp_kses_post($args['short_description'])); }
        $p->save();
        EACM_Security::log('mcp', 'warning', 'Product content updated via MCP (product ID ' . $id . ').');
        return array('updated' => true, 'product' => $this->product_data(wc_get_product($id), true), 'changed_fields_only' => array('name','description','short_description'));
    }
}
