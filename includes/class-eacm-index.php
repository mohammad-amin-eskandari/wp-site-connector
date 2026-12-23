<?php
if (!defined('ABSPATH')) { exit; }

/**
 * Index coverage, rich results, HTTPS and Core Web Vitals reporting.
 *
 * Google does not expose the Search Console "Pages", "Core Web Vitals", "HTTPS" and
 * "Rich results" reports through any API. This class rebuilds them from the data that IS
 * available:
 *   - URL Inspection API (per URL: coverage state, canonical, robots, fetch state, rich results)
 *   - Sitemaps API (submitted sitemaps, errors and warnings)
 *   - Chrome UX Report API (real-user Core Web Vitals; requires an API key)
 * Every inspected URL is stored in a local table so results survive the daily API quota.
 */
class EACM_Index {
    const DAILY_QUOTA_SAFE = 1900;   // Google allows 2,000 inspections / day / property.
    const CRUX_ENDPOINT = 'https://chromeuxreport.googleapis.com/v1/records:queryRecord';
    const MAX_URLS = 30000;

    private $google;

    public function __construct($google) {
        $this->google = $google;
        add_action('wp_ajax_eacm_index_sync', array($this, 'ajax_sync'));
        add_action('wp_ajax_eacm_index_step', array($this, 'ajax_step'));
        add_action('wp_ajax_eacm_index_live', array($this, 'ajax_live'));
        add_action('wp_ajax_eacm_index_reset', array($this, 'ajax_reset'));
    }

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'eacm_index';
    }

    /* ------------------------------------------------------------------ */
    /* Helpers (pure, unit-testable)                                       */
    /* ------------------------------------------------------------------ */

    /** True if $url may be inspected under the Search Console property $site. */
    public static function url_in_property($url, $site) {
        $site = trim((string) $site);
        $parts = wp_parse_url($url);
        if (!$parts || empty($parts['host']) || empty($parts['scheme']) || !in_array(strtolower($parts['scheme']), array('http', 'https'), true)) { return false; }
        if (stripos($site, 'sc-domain:') === 0) {
            $domain = strtolower(substr($site, 10));
            $host = strtolower($parts['host']);
            return $host === $domain || substr($host, -strlen('.' . $domain)) === '.' . $domain;
        }
        return $site !== '' && strpos($url, $site) === 0;
    }

    /** Normalize a coverage state so that curly quotes etc. do not break label lookups. */
    public static function normalize_state($state) {
        $state = str_replace(array("\xE2\x80\x98", "\xE2\x80\x99", "\xE2\x80\x9C", "\xE2\x80\x9D"), array("'", "'", '"', '"'), (string) $state);
        return strtolower(trim($state));
    }

    public static function state_label($state) {
        static $map = null;
        if ($map === null) {
            $map = array(
                'submitted and indexed' => 'ارسال‌شده و ایندکس‌شده',
                'indexed, not submitted in sitemap' => 'ایندکس‌شده، ولی در سایت‌مپ نیست',
                'crawled - currently not indexed' => 'خزیده‌شده - فعلاً ایندکس نشده',
                'discovered - currently not indexed' => 'کشف‌شده - فعلاً ایندکس نشده',
                'not found (404)' => 'یافت نشد (404)',
                'soft 404' => 'Soft 404',
                'submitted url seems to be a soft 404' => 'Soft 404 در URL ارسالی',
                'page with redirect' => 'صفحه با ریدایرکت',
                'redirect error' => 'خطای ریدایرکت',
                'duplicate without user-selected canonical' => 'تکراری بدون canonical انتخابی',
                'duplicate, google chose different canonical than user' => 'تکراری؛ گوگل canonical دیگری انتخاب کرد',
                'duplicate, submitted url not selected as canonical' => 'تکراری؛ URL ارسالی canonical نشد',
                'alternate page with proper canonical tag' => 'صفحه جایگزین با canonical درست',
                'blocked by robots.txt' => 'مسدود با robots.txt',
                "excluded by 'noindex' tag" => "حذف‌شده با تگ noindex",
                'blocked due to unauthorized request (401)' => 'مسدود: خطای 401',
                'blocked due to access forbidden (403)' => 'مسدود: خطای 403',
                'blocked due to other 4xx issue' => 'مسدود: سایر خطاهای 4xx',
                'server error (5xx)' => 'خطای سرور (5xx)',
                'submitted url has crawl issue' => 'URL ارسالی مشکل خزش دارد',
                'url is unknown to google' => 'URL برای گوگل ناشناخته است',
                'url is not on google' => 'URL در گوگل نیست',
            );
        }
        $key = self::normalize_state($state);
        if ($key === '') { return 'نامشخص'; }
        return isset($map[$key]) ? $map[$key] : (string) $state;
    }

    /** Parse the JSON returned by urlInspection/index:inspect into a flat row. */
    public static function parse_inspection($json) {
        $r = isset($json['inspectionResult']) && is_array($json['inspectionResult']) ? $json['inspectionResult'] : array();
        $idx = isset($r['indexStatusResult']) && is_array($r['indexStatusResult']) ? $r['indexStatusResult'] : array();
        $rich = isset($r['richResultsResult']) && is_array($r['richResultsResult']) ? $r['richResultsResult'] : array();
        $crawl = isset($idx['lastCrawlTime']) ? strtotime((string) $idx['lastCrawlTime']) : 0;

        $rich_compact = array(); $errors = 0; $warnings = 0;
        if (!empty($rich['detectedItems']) && is_array($rich['detectedItems'])) {
            foreach ($rich['detectedItems'] as $group) {
                $type = isset($group['richResultType']) ? (string) $group['richResultType'] : '';
                $items = array();
                if (!empty($group['items']) && is_array($group['items'])) {
                    foreach ($group['items'] as $item) {
                        $issues = array();
                        if (!empty($item['issues']) && is_array($item['issues'])) {
                            foreach ($item['issues'] as $issue) {
                                $sev = isset($issue['severity']) ? strtoupper((string) $issue['severity']) : '';
                                if ($sev === 'ERROR') { $errors++; } elseif ($sev === 'WARNING') { $warnings++; }
                                $issues[] = array('m' => isset($issue['issueMessage']) ? (string) $issue['issueMessage'] : '', 's' => $sev);
                            }
                        }
                        $items[] = array('n' => isset($item['name']) ? (string) $item['name'] : '', 'i' => $issues);
                    }
                }
                $rich_compact[] = array('t' => $type, 'items' => $items);
            }
        }
        return array(
            'verdict' => isset($idx['verdict']) ? (string) $idx['verdict'] : '',
            'coverage_state' => isset($idx['coverageState']) ? (string) $idx['coverageState'] : '',
            'robots_txt_state' => isset($idx['robotsTxtState']) ? (string) $idx['robotsTxtState'] : '',
            'indexing_state' => isset($idx['indexingState']) ? (string) $idx['indexingState'] : '',
            'page_fetch_state' => isset($idx['pageFetchState']) ? (string) $idx['pageFetchState'] : '',
            'google_canonical' => isset($idx['googleCanonical']) ? (string) $idx['googleCanonical'] : '',
            'user_canonical' => isset($idx['userCanonical']) ? (string) $idx['userCanonical'] : '',
            'last_crawl_time' => $crawl ? gmdate('Y-m-d H:i:s', $crawl) : null,
            'crawled_as' => isset($idx['crawledAs']) ? (string) $idx['crawledAs'] : '',
            'sitemaps' => !empty($idx['sitemap']) && is_array($idx['sitemap']) ? implode('|', array_map('strval', $idx['sitemap'])) : '',
            'mobile_verdict' => isset($r['mobileUsabilityResult']['verdict']) ? (string) $r['mobileUsabilityResult']['verdict'] : '',
            'amp_verdict' => isset($r['ampResult']['verdict']) ? (string) $r['ampResult']['verdict'] : '',
            'rich_verdict' => isset($rich['verdict']) ? (string) $rich['verdict'] : '',
            'rich_errors' => $errors,
            'rich_warnings' => $warnings,
            'rich_json' => $rich_compact ? wp_json_encode($rich_compact, JSON_UNESCAPED_UNICODE) : '',
        );
    }

    /** Parse a sitemap body. Returns array('type' => 'index'|'urlset'|'invalid', 'locs' => string[]). */
    public static function parse_sitemap_xml($body) {
        $out = array('type' => 'invalid', 'locs' => array());
        if (!is_string($body) || $body === '') { return $out; }
        if (substr($body, 0, 2) === "\x1f\x8b" && function_exists('gzdecode')) {
            $decoded = @gzdecode($body);
            if ($decoded !== false) { $body = $decoded; }
        }
        if (!function_exists('simplexml_load_string')) {
            // Hosts without the SimpleXML extension: fall back to a conservative <loc> scan.
            $is_index = stripos($body, '<sitemapindex') !== false;
            if (!$is_index && stripos($body, '<urlset') === false) { return $out; }
            $out['type'] = $is_index ? 'index' : 'urlset';
            $scan = preg_replace('#<image:image\b.*?</image:image>|<video:video\b.*?</video:video>#is', '', $body);
            if (preg_match_all('#<loc>\s*(?:<!\[CDATA\[)?\s*([^<\]\s][^<\]]*?)\s*(?:\]\]>)?\s*</loc>#i', (string) $scan, $m)) {
                foreach ($m[1] as $loc) { $out['locs'][] = html_entity_decode(trim($loc), ENT_QUOTES | ENT_XML1, 'UTF-8'); }
            }
            return $out;
        }
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$xml) { return $out; }
        $name = $xml->getName();
        if ($name === 'sitemapindex') {
            $out['type'] = 'index';
            foreach ($xml->sitemap as $node) { $loc = trim((string) $node->loc); if ($loc !== '') { $out['locs'][] = $loc; } }
        } elseif ($name === 'urlset') {
            $out['type'] = 'urlset';
            foreach ($xml->url as $node) { $loc = trim((string) $node->loc); if ($loc !== '') { $out['locs'][] = $loc; } }
        }
        return $out;
    }

    public static function cwv_thresholds() {
        // metric => array(good_max, poor_min) in the metric's own unit (ms, or unitless for CLS).
        return array(
            'LCP' => array('key' => 'largest_contentful_paint', 'good' => 2500, 'poor' => 4000, 'unit' => 'ms'),
            'INP' => array('key' => 'interaction_to_next_paint', 'good' => 200, 'poor' => 500, 'unit' => 'ms'),
            'CLS' => array('key' => 'cumulative_layout_shift', 'good' => 0.1, 'poor' => 0.25, 'unit' => ''),
            'FCP' => array('key' => 'first_contentful_paint', 'good' => 1800, 'poor' => 3000, 'unit' => 'ms'),
            'TTFB' => array('key' => 'experimental_time_to_first_byte', 'good' => 800, 'poor' => 1800, 'unit' => 'ms'),
        );
    }

    public static function classify_metric($value, $good, $poor) {
        if (!is_numeric($value)) { return 'no_data'; }
        $value = (float) $value;
        if ($value <= $good) { return 'good'; }
        if ($value > $poor) { return 'poor'; }
        return 'needs_improvement';
    }

    /** Convert a CrUX queryRecord response to flat metrics with Google's good / needs improvement / poor labels. */
    public static function parse_crux($data) {
        $metrics = isset($data['record']['metrics']) && is_array($data['record']['metrics']) ? $data['record']['metrics'] : array();
        $out = array('metrics' => array(), 'cwv_status' => 'no_data');
        foreach (self::cwv_thresholds() as $label => $spec) {
            $m = isset($metrics[$spec['key']]) ? $metrics[$spec['key']] : null;
            if (!$m) { $out['metrics'][$label] = array('p75' => null, 'status' => 'no_data', 'good_pct' => null, 'ni_pct' => null, 'poor_pct' => null); continue; }
            $p75 = isset($m['percentiles']['p75']) ? $m['percentiles']['p75'] : null;
            $hist = isset($m['histogram']) && is_array($m['histogram']) ? $m['histogram'] : array();
            $pct = function($i) use ($hist) { return isset($hist[$i]['density']) ? round(((float) $hist[$i]['density']) * 100, 1) : null; };
            $out['metrics'][$label] = array(
                'p75' => is_numeric($p75) ? (float) $p75 : null,
                'unit' => $spec['unit'],
                'status' => self::classify_metric($p75, $spec['good'], $spec['poor']),
                'good_pct' => $pct(0), 'ni_pct' => $pct(1), 'poor_pct' => $pct(2),
            );
        }
        $core = array('LCP', 'INP', 'CLS');
        $statuses = array();
        foreach ($core as $c) { $statuses[] = $out['metrics'][$c]['status']; }
        $known = array_filter($statuses, function($s) { return $s !== 'no_data'; });
        if ($known) {
            if (in_array('poor', $known, true)) { $out['cwv_status'] = 'poor'; }
            elseif (in_array('needs_improvement', $known, true)) { $out['cwv_status'] = 'needs_improvement'; }
            elseif (count($known) < 3) { $out['cwv_status'] = 'good_partial_data'; }
            else { $out['cwv_status'] = 'good'; }
        }
        if (!empty($data['record']['collectionPeriod'])) {
            $p = $data['record']['collectionPeriod'];
            $fmt = function($d) { return isset($d['year'], $d['month'], $d['day']) ? sprintf('%04d-%02d-%02d', $d['year'], $d['month'], $d['day']) : null; };
            $out['period'] = array('from' => isset($p['firstDate']) ? $fmt($p['firstDate']) : null, 'to' => isset($p['lastDate']) ? $fmt($p['lastDate']) : null);
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* Quota                                                               */
    /* ------------------------------------------------------------------ */

    private function quota_day() {
        try { $dt = new DateTimeImmutable('now', new DateTimeZone('America/Los_Angeles')); return $dt->format('Y-m-d'); }
        catch (Exception $e) { return gmdate('Y-m-d'); }
    }

    public function quota_used() {
        $q = get_option('eacm_inspect_quota', array());
        return (is_array($q) && isset($q['date']) && $q['date'] === $this->quota_day()) ? (int) $q['count'] : 0;
    }

    private function quota_add($n) {
        update_option('eacm_inspect_quota', array('date' => $this->quota_day(), 'count' => $this->quota_used() + (int) $n), false);
    }

    private function quota_set_full() {
        update_option('eacm_inspect_quota', array('date' => $this->quota_day(), 'count' => 2000), false);
    }

    /* ------------------------------------------------------------------ */
    /* Queue building                                                      */
    /* ------------------------------------------------------------------ */

    private function property() {
        $s = EACM_Security::settings();
        return isset($s['gsc_site_url']) ? trim((string) $s['gsc_site_url']) : '';
    }

    private function add_candidate(&$urls, $url, $source, $in_sitemap) {
        $url = trim((string) $url);
        $hash_pos = strpos($url, '#');
        if ($hash_pos !== false) { $url = substr($url, 0, $hash_pos); }
        if ($url === '' || strlen($url) > 2000) { return; }
        if (!self::url_in_property($url, $this->property())) { return; }
        if (preg_match('/\.(jpe?g|png|gif|webp|svg|avif|css|js|ico|woff2?|zip|mp4)(\?|$)/i', $url)) { return; }
        if (isset($urls[$url])) {
            if ($in_sitemap) { $urls[$url]['in_sitemap'] = 1; }
            return;
        }
        if (count($urls) >= self::MAX_URLS) { return; }
        $urls[$url] = array('source' => $source, 'in_sitemap' => $in_sitemap ? 1 : 0);
    }

    private function read_sitemap($location, &$urls, &$files_left, $depth, &$notes) {
        if ($files_left <= 0 || $depth > 3) { return; }
        $files_left--;
        $response = wp_remote_get($location, array('timeout' => 20, 'redirection' => 3, 'headers' => array('Accept' => 'application/xml,text/xml,*/*')));
        if (is_wp_error($response)) { $notes[] = 'خواندن سایت‌مپ ناموفق: ' . $location . ' (' . $response->get_error_message() . ')'; return; }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) { $notes[] = 'سایت‌مپ با کد HTTP ' . $code . ' پاسخ داد: ' . $location; return; }
        $parsed = self::parse_sitemap_xml(wp_remote_retrieve_body($response));
        if ($parsed['type'] === 'invalid') { $notes[] = 'سایت‌مپ XML معتبر نیست: ' . $location; return; }
        if ($parsed['type'] === 'index') {
            foreach ($parsed['locs'] as $child) { $this->read_sitemap($child, $urls, $files_left, $depth + 1, $notes); }
            return;
        }
        foreach ($parsed['locs'] as $loc) { $this->add_candidate($urls, $loc, 'sitemap', true); }
    }

    /**
     * Collect candidate URLs from submitted sitemaps, Search Console pages with impressions
     * and published WordPress content, and store them in the queue table.
     */
    public function sync_queue($include_wp = true, $include_gsc = true) {
        global $wpdb;
        if (!$this->google->is_connected()) { return new WP_Error('eacm_not_connected', 'اتصال گوگل برقرار نیست.'); }
        if ($this->property() === '') { return new WP_Error('eacm_gsc_site', 'آدرس Property در Search Console وارد نشده است.'); }
        @set_time_limit(120);
        $urls = array(); $notes = array(); $counts = array('sitemap' => 0, 'gsc' => 0, 'wp' => 0);

        $paths = array();
        $sm = $this->google->list_sitemaps();
        if (is_wp_error($sm)) { $notes[] = 'فهرست سایت‌مپ‌ها از Search Console دریافت نشد: ' . $sm->get_error_message(); }
        elseif (!empty($sm['sitemap'])) { foreach ($sm['sitemap'] as $item) { if (!empty($item['path'])) { $paths[] = $item['path']; } } }
        if (!$paths) { $paths = array_filter(array(home_url('/sitemap_index.xml'), get_sitemap_url('index'), home_url('/sitemap.xml'))); $notes[] = 'سایت‌مپی در Search Console ثبت نشده؛ آدرس‌های پیش‌فرض آزمایش شدند.'; }
        $files_left = 60;
        foreach (array_unique($paths) as $path) { $this->read_sitemap($path, $urls, $files_left, 0, $notes); }
        $counts['sitemap'] = count($urls);

        if ($include_gsc) {
            $to = gmdate('Y-m-d', time() - 3 * DAY_IN_SECONDS);
            $from = gmdate('Y-m-d', time() - 93 * DAY_IN_SECONDS);
            $gsc = $this->google->run_gsc_query(array('page'), $from, $to, 5000);
            if (is_wp_error($gsc)) { $notes[] = 'صفحات Search Console دریافت نشد: ' . $gsc->get_error_message(); }
            else { $before = count($urls); foreach ($gsc['rows'] as $row) { if (!empty($row['page'])) { $this->add_candidate($urls, $row['page'], 'gsc', false); } } $counts['gsc'] = count($urls) - $before; }
        }

        if ($include_wp) {
            $before = count($urls);
            $types = array_values(array_filter(array('page', 'post', 'product'), 'post_type_exists'));
            if ($types) {
                $ids = get_posts(array('post_type' => $types, 'post_status' => 'publish', 'posts_per_page' => 5000, 'fields' => 'ids', 'orderby' => 'modified', 'order' => 'DESC', 'no_found_rows' => true, 'suppress_filters' => true));
                foreach ($ids as $id) { $link = get_permalink($id); if ($link) { $this->add_candidate($urls, $link, 'wp', false); } }
            }
            foreach (array('product_cat', 'category') as $tax) {
                if (!taxonomy_exists($tax)) { continue; }
                $terms = get_terms(array('taxonomy' => $tax, 'hide_empty' => true, 'number' => 2000, 'fields' => 'ids'));
                if (is_wp_error($terms)) { continue; }
                foreach ($terms as $term_id) { $link = get_term_link((int) $term_id, $tax); if (!is_wp_error($link)) { $this->add_candidate($urls, $link, 'wp', false); } }
            }
            $this->add_candidate($urls, home_url('/'), 'wp', false);
            $counts['wp'] = count($urls) - $before;
        }

        $table = self::table();
        $now = current_time('mysql', true);
        $chunks = array_chunk($urls, 200, true);
        foreach ($chunks as $chunk) {
            $tuples = array();
            foreach ($chunk as $url => $meta) { $tuples[] = $wpdb->prepare('(%s,%s,%s,%d,%s)', sha1($url), $url, $meta['source'], $meta['in_sitemap'], $now); }
            if (!$tuples) { continue; }
            $sql = $wpdb->prepare('INSERT INTO %i (url_hash,url,source,in_sitemap,created_at) VALUES ', $table) . implode(',', $tuples) . ' ON DUPLICATE KEY UPDATE in_sitemap = GREATEST(in_sitemap, VALUES(in_sitemap))';
            if (false === $wpdb->query($sql)) { return new WP_Error('eacm_index_db', 'ذخیره فهرست URL در پایگاه داده ناموفق بود.'); }
        }
        $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
        return array('found' => count($urls), 'by_source' => $counts, 'total_in_queue' => $total, 'notes' => array_slice($notes, 0, 10), 'capped' => count($urls) >= self::MAX_URLS);
    }

    /* ------------------------------------------------------------------ */
    /* Inspection                                                          */
    /* ------------------------------------------------------------------ */

    private function save_result($id, $parsed, $error = '') {
        global $wpdb;
        if ($parsed) {
            $data = $parsed;
            $formats = array();
            foreach (array_keys($data) as $k) { $formats[] = in_array($k, array('rich_errors', 'rich_warnings'), true) ? '%d' : '%s'; }
        } else {
            $data = array('verdict' => 'ERROR', 'coverage_state' => '', 'rich_json' => '');
            $formats = array('%s', '%s', '%s');
        }
        $data['error'] = $error; $formats[] = '%s';
        $data['inspected_at'] = current_time('mysql', true); $formats[] = '%s';
        $wpdb->update(self::table(), $data, array('id' => (int) $id), $formats, array('%d'));
    }

    /**
     * Inspect up to $limit queued URLs (stale or never inspected). Stops when the time budget
     * or the daily quota is used up. Safe to call repeatedly.
     */
    public function process_batch($limit = 20, $ttl_days = 7, $time_budget = 25, $only_new = false) {
        global $wpdb;
        $table = self::table();
        $limit = max(1, min(100, (int) $limit));
        $ttl_days = max(1, min(60, (int) $ttl_days));
        $site = $this->property();
        if (!$this->google->is_connected()) { return new WP_Error('eacm_not_connected', 'اتصال گوگل برقرار نیست.'); }
        if ($site === '') { return new WP_Error('eacm_gsc_site', 'آدرس Property در Search Console وارد نشده است.'); }
        $remaining_quota = self::DAILY_QUOTA_SAFE - $this->quota_used();
        if ($remaining_quota <= 0) { return array('processed' => 0, 'errors' => 0, 'quota_hit' => true, 'pending' => $this->pending_count($ttl_days, $only_new), 'message' => 'سهمیه روزانه URL Inspection (حدود ۲۰۰۰ در روز) تمام شده است؛ فردا ادامه دهید.'); }
        $limit = min($limit, $remaining_quota);
        $cutoff = gmdate('Y-m-d H:i:s', time() - $ttl_days * DAY_IN_SECONDS);
        $where = $only_new ? 'inspected_at IS NULL' : '(inspected_at IS NULL OR inspected_at < %s)';
        $sql = $only_new
            ? $wpdb->prepare("SELECT id, url FROM %i WHERE $where ORDER BY in_sitemap DESC, id ASC LIMIT %d", $table, $limit)
            : $wpdb->prepare("SELECT id, url FROM %i WHERE $where ORDER BY (inspected_at IS NULL) DESC, in_sitemap DESC, id ASC LIMIT %d", $table, $cutoff, $limit);
        $rows = $wpdb->get_results($sql, ARRAY_A);
        $start = microtime(true); $processed = 0; $errors = 0; $quota_hit = false; $fatal = '';
        foreach ((array) $rows as $row) {
            if ((microtime(true) - $start) > $time_budget) { break; }
            $result = $this->google->inspect_url($row['url'], $site);
            if (is_wp_error($result)) {
                $data = $result->get_error_data();
                $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : 0;
                if ($status === 429) { $quota_hit = true; $this->quota_set_full(); break; }
                if ($status === 401 || $status === 403) { $fatal = $result->get_error_message() . ' — مطمئن شوید دسترسی Search Console (scope) و مالکیت/دسترسی Property درست است؛ در صورت نیاز اتصال گوگل را دوباره تأیید کنید.'; break; }
                if ($status >= 500 || $status === 0) { $fatal = 'خطای موقت سرویس گوگل: ' . $result->get_error_message(); break; }
                $this->save_result($row['id'], null, mb_substr($result->get_error_message(), 0, 250));
                $errors++; $processed++; $this->quota_add(1);
                continue;
            }
            $this->save_result($row['id'], self::parse_inspection($result));
            $processed++; $this->quota_add(1);
            usleep(120000); // stay well below 600 queries / minute
        }
        $out = array('processed' => $processed, 'errors' => $errors, 'quota_hit' => $quota_hit, 'pending' => $this->pending_count($ttl_days, $only_new), 'quota_used_today' => $this->quota_used());
        if ($fatal) { $out['message'] = $fatal; $out['fatal'] = true; }
        elseif ($quota_hit) { $out['message'] = 'سهمیه روزانه گوگل پر شد؛ بررسی فردا ادامه پیدا می‌کند.'; }
        return $out;
    }

    public function pending_count($ttl_days = 7, $only_new = false) {
        global $wpdb;
        if ($only_new) { return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE inspected_at IS NULL', self::table())); }
        $cutoff = gmdate('Y-m-d H:i:s', time() - max(1, (int) $ttl_days) * DAY_IN_SECONDS);
        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE inspected_at IS NULL OR inspected_at < %s', self::table(), $cutoff));
    }

    /** Inspect one URL immediately (also refreshes the stored row). */
    public function inspect_now($url) {
        global $wpdb;
        $site = $this->property();
        $url = esc_url_raw(trim((string) $url));
        if (!$url || !self::url_in_property($url, $site)) { return new WP_Error('eacm_url_property', 'این URL داخل Property انتخاب‌شده در Search Console نیست.'); }
        $result = $this->google->inspect_url($url, $site);
        if (is_wp_error($result)) { return $result; }
        $this->quota_add(1);
        $parsed = self::parse_inspection($result);
        $table = self::table();
        $hash = sha1($url);
        $id = (int) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE url_hash = %s', $table, $hash));
        if (!$id) {
            $wpdb->insert($table, array('url_hash' => $hash, 'url' => $url, 'source' => 'manual', 'in_sitemap' => 0, 'created_at' => current_time('mysql', true)), array('%s', '%s', '%s', '%d', '%s'));
            $id = (int) $wpdb->insert_id;
        }
        if ($id) { $this->save_result($id, $parsed); }
        $parsed['url'] = $url;
        $parsed['coverage_label_fa'] = self::state_label($parsed['coverage_state']);
        $parsed['rich_results'] = $parsed['rich_json'] ? json_decode($parsed['rich_json'], true) : array();
        unset($parsed['rich_json']);
        return $parsed;
    }

    /* ------------------------------------------------------------------ */
    /* Reports built from stored inspections                               */
    /* ------------------------------------------------------------------ */

    public function summary($samples = 5) {
        global $wpdb;
        $table = self::table();
        $samples = max(0, min(20, (int) $samples));
        $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
        $inspected = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE inspected_at IS NOT NULL AND error = ''", $table));
        $failed = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE error <> ''", $table));
        $last = $wpdb->get_var($wpdb->prepare('SELECT MAX(inspected_at) FROM %i', $table));
        $out = array(
            'property' => $this->property(),
            'queue' => array('total_urls' => $total, 'inspected_ok' => $inspected, 'inspection_failed' => $failed, 'never_inspected' => (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE inspected_at IS NULL', $table)), 'last_inspected_utc' => $last, 'quota_used_today' => $this->quota_used(), 'daily_quota_limit' => 2000),
            'indexed_vs_not' => array(), 'by_coverage_state' => array(), 'by_page_fetch_state' => array(), 'by_robots_txt_state' => array(), 'by_indexing_state' => array(),
            'canonical' => array(), 'sitemap_cross_check' => array(), 'crawl_freshness' => array(), 'mobile_usability' => array(),
        );
        if ($inspected === 0) { $out['note'] = 'هنوز URL بررسی نشده است. ابتدا فهرست URL را همگام‌سازی کنید و سپس بررسی را اجرا کنید.'; return $out; }

        $rows = $wpdb->get_results($wpdb->prepare("SELECT coverage_state, verdict, COUNT(*) AS c FROM %i WHERE inspected_at IS NOT NULL AND error = '' GROUP BY coverage_state, verdict ORDER BY c DESC", $table), ARRAY_A);
        $group = array('indexed' => 0, 'not_indexed' => 0);
        foreach ($rows as $r) {
            $is_indexed = ($r['verdict'] === 'PASS');
            $group[$is_indexed ? 'indexed' : 'not_indexed'] += (int) $r['c'];
            $item = array('coverage_state' => $r['coverage_state'] !== '' ? $r['coverage_state'] : '(unspecified)', 'label_fa' => self::state_label($r['coverage_state']), 'verdict' => $r['verdict'], 'count' => (int) $r['c'], 'percent' => round(((int) $r['c'] / $inspected) * 100, 1));
            if ($samples > 0) {
                $item['sample_urls'] = $wpdb->get_col($wpdb->prepare("SELECT url FROM %i WHERE coverage_state = %s AND verdict = %s AND error = '' ORDER BY in_sitemap DESC, id ASC LIMIT %d", $table, $r['coverage_state'], $r['verdict'], $samples));
            }
            $out['by_coverage_state'][] = $item;
        }
        $out['indexed_vs_not'] = array('indexed' => $group['indexed'], 'not_indexed' => $group['not_indexed'], 'indexed_percent' => round($group['indexed'] / $inspected * 100, 1));

        foreach (array('page_fetch_state' => 'by_page_fetch_state', 'robots_txt_state' => 'by_robots_txt_state', 'indexing_state' => 'by_indexing_state') as $col => $key) {
            $res = $wpdb->get_results($wpdb->prepare("SELECT %i AS v, COUNT(*) AS c FROM %i WHERE inspected_at IS NOT NULL AND error = '' GROUP BY %i ORDER BY c DESC", $col, $table, $col), ARRAY_A);
            foreach ($res as $r) { $out[$key][] = array('value' => $r['v'] !== '' ? $r['v'] : '(unspecified)', 'count' => (int) $r['c']); }
        }

        $mismatch = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE error = '' AND google_canonical <> '' AND user_canonical <> '' AND google_canonical <> user_canonical", $table));
        $no_user = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE error = '' AND inspected_at IS NOT NULL AND user_canonical = ''", $table));
        $out['canonical'] = array(
            'google_chose_different_canonical' => $mismatch,
            'no_user_declared_canonical' => $no_user,
            'sample_mismatches' => $wpdb->get_results($wpdb->prepare("SELECT url, user_canonical, google_canonical FROM %i WHERE error = '' AND google_canonical <> '' AND user_canonical <> '' AND google_canonical <> user_canonical ORDER BY id LIMIT %d", $table, max(1, $samples)), ARRAY_A),
        );
        $out['sitemap_cross_check'] = array(
            'in_sitemap_total' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE in_sitemap = 1 AND error = '' AND inspected_at IS NOT NULL", $table)),
            'in_sitemap_but_not_indexed' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE in_sitemap = 1 AND error = '' AND inspected_at IS NOT NULL AND verdict <> 'PASS'", $table)),
            'indexed_but_not_in_sitemap' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE in_sitemap = 0 AND error = '' AND verdict = 'PASS'", $table)),
        );
        $d30 = gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS);
        $d90 = gmdate('Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS);
        $out['crawl_freshness'] = array(
            'never_crawled' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE error = '' AND inspected_at IS NOT NULL AND last_crawl_time IS NULL", $table)),
            'last_crawl_older_than_30_days' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE last_crawl_time IS NOT NULL AND last_crawl_time < %s", $table, $d30)),
            'last_crawl_older_than_90_days' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE last_crawl_time IS NOT NULL AND last_crawl_time < %s", $table, $d90)),
        );
        $mob = $wpdb->get_results($wpdb->prepare("SELECT mobile_verdict AS v, COUNT(*) AS c FROM %i WHERE error = '' AND mobile_verdict <> '' GROUP BY mobile_verdict", $table), ARRAY_A);
        foreach ($mob as $r) { $out['mobile_usability'][] = array('verdict' => $r['v'], 'count' => (int) $r['c']); }
        $out['rich_results'] = $this->rich_summary();
        $out['https'] = $this->https_from_db();
        $out['notes'] = array('Google این آمار را مستقیم از API نمی‌دهد؛ این گزارش از بررسی تک‌تک URLها با URL Inspection API ساخته شده و فقط شامل URLهای بررسی‌شده است.', 'اگر تعداد URLهای بررسی‌نشده زیاد است، بررسی را در روزهای بعد ادامه دهید (سقف گوگل حدود ۲۰۰۰ بررسی در روز برای هر Property).');
        return $out;
    }

    public function rich_summary() {
        global $wpdb;
        $rows = $wpdb->get_col($wpdb->prepare("SELECT rich_json FROM %i WHERE rich_json <> '' AND error = '' LIMIT 20000", self::table()));
        $inspected = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE inspected_at IS NOT NULL AND error = ''", self::table()));
        $types = array(); $with_items = 0;
        foreach ($rows as $json) {
            $groups = json_decode($json, true);
            if (!is_array($groups)) { continue; }
            $with_items++;
            foreach ($groups as $g) {
                $t = isset($g['t']) && $g['t'] !== '' ? $g['t'] : 'Unknown';
                if (!isset($types[$t])) { $types[$t] = array('type' => $t, 'urls' => 0, 'items' => 0, 'valid_items' => 0, 'items_with_errors' => 0, 'items_with_warnings' => 0, 'issues' => array()); }
                $types[$t]['urls']++;
                foreach ((array) (isset($g['items']) ? $g['items'] : array()) as $item) {
                    $types[$t]['items']++;
                    $e = 0; $w = 0;
                    foreach ((array) (isset($item['i']) ? $item['i'] : array()) as $issue) {
                        $key = (isset($issue['s']) ? $issue['s'] : '') . '|' . (isset($issue['m']) ? $issue['m'] : '');
                        if (!isset($types[$t]['issues'][$key])) { $types[$t]['issues'][$key] = array('severity' => isset($issue['s']) ? $issue['s'] : '', 'message' => isset($issue['m']) ? $issue['m'] : '', 'items' => 0); }
                        $types[$t]['issues'][$key]['items']++;
                        if (isset($issue['s']) && $issue['s'] === 'ERROR') { $e = 1; } elseif (isset($issue['s']) && $issue['s'] === 'WARNING') { $w = 1; }
                    }
                    if ($e) { $types[$t]['items_with_errors']++; } elseif ($w) { $types[$t]['items_with_warnings']++; } else { $types[$t]['valid_items']++; }
                }
            }
        }
        foreach ($types as &$t) { $t['issues'] = array_values($t['issues']); usort($t['issues'], function($a, $b) { return $b['items'] <=> $a['items']; }); }
        unset($t);
        $list = array_values($types);
        usort($list, function($a, $b) { return $b['urls'] <=> $a['urls']; });
        return array('inspected_urls' => $inspected, 'urls_with_rich_results' => $with_items, 'types' => $list, 'note' => 'گزارش ریچ‌ریزالت‌ها (مثلاً Product snippets، Merchant listings، Breadcrumbs، FAQ) فقط برای URLهای بررسی‌شده است. اگر URL محصولی در این فهرست نیست، یعنی گوگل در آن صفحه آیتم ساختاریافته‌ای تشخیص نداده است.');
    }

    private function https_from_db() {
        global $wpdb;
        $table = self::table();
        return array(
            'http_urls_in_queue' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE url LIKE %s", $table, 'http://%')),
            'google_canonical_is_http' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE google_canonical LIKE %s", $table, 'http://%')),
            'user_canonical_is_http' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE user_canonical LIKE %s", $table, 'http://%')),
            'sitemap_urls_http' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE in_sitemap = 1 AND url LIKE %s", $table, 'http://%')),
            'https_urls_in_queue' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE url LIKE %s", $table, 'https://%')),
        );
    }

    public function urls($args) {
        global $wpdb;
        $table = self::table();
        $limit = max(1, min(250, isset($args['limit']) ? (int) $args['limit'] : 50));
        $page = max(1, min(1000, isset($args['page']) ? (int) $args['page'] : 1));
        $where = array("inspected_at IS NOT NULL", "error = ''"); $params = array();
        if (!empty($args['coverage_state'])) { $where[] = 'coverage_state LIKE %s'; $params[] = '%' . $wpdb->esc_like(sanitize_text_field($args['coverage_state'])) . '%'; }
        if (!empty($args['verdict']) && in_array($args['verdict'], array('PASS', 'NEUTRAL', 'FAIL', 'PARTIAL', 'VERDICT_UNSPECIFIED'), true)) { $where[] = 'verdict = %s'; $params[] = $args['verdict']; }
        if (isset($args['in_sitemap']) && $args['in_sitemap'] !== '') { $where[] = 'in_sitemap = %d'; $params[] = !empty($args['in_sitemap']) ? 1 : 0; }
        if (!empty($args['rich_type'])) { $where[] = 'rich_json LIKE %s'; $params[] = '%' . $wpdb->esc_like('"t":"' . sanitize_text_field($args['rich_type'])) . '%'; }
        if (!empty($args['rich_errors_only'])) { $where[] = 'rich_errors > 0'; }
        if (!empty($args['url_contains'])) { $where[] = 'url LIKE %s'; $params[] = '%' . $wpdb->esc_like(sanitize_text_field($args['url_contains'])) . '%'; }
        $clause = implode(' AND ', $where);
        $count_sql = "SELECT COUNT(*) FROM %i WHERE $clause";
        $total = (int) $wpdb->get_var($wpdb->prepare($count_sql, array_merge(array($table), $params)));
        $sql = "SELECT url, verdict, coverage_state, page_fetch_state, robots_txt_state, indexing_state, google_canonical, user_canonical, last_crawl_time, in_sitemap, rich_verdict, rich_errors, rich_warnings, inspected_at FROM %i WHERE $clause ORDER BY id ASC LIMIT %d OFFSET %d";
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge(array($table), $params, array($limit, ($page - 1) * $limit))), ARRAY_A);
        return array('items' => $rows ? $rows : array(), 'count' => $rows ? count($rows) : 0, 'total_matching' => $total, 'page' => $page, 'limit' => $limit, 'truncated' => $total > $page * $limit);
    }

    /** All stored rows, streamed in chunks, for CSV export. */
    public function export_rows($offset, $limit) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare("SELECT url, source, in_sitemap, verdict, coverage_state, page_fetch_state, robots_txt_state, indexing_state, google_canonical, user_canonical, last_crawl_time, crawled_as, sitemaps, mobile_verdict, amp_verdict, rich_verdict, rich_errors, rich_warnings, inspected_at, error FROM %i ORDER BY id ASC LIMIT %d OFFSET %d", self::table(), (int) $limit, (int) $offset), ARRAY_A);
    }

    public function reset_queue() {
        global $wpdb;
        $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', self::table()));
    }

    /* ------------------------------------------------------------------ */
    /* Live reports: sitemaps, HTTPS, Core Web Vitals                      */
    /* ------------------------------------------------------------------ */

    public function sitemaps_report() {
        $data = $this->google->list_sitemaps();
        if (is_wp_error($data)) { return $data; }
        $items = array();
        foreach ((isset($data['sitemap']) ? $data['sitemap'] : array()) as $s) {
            $contents = array();
            foreach ((isset($s['contents']) ? $s['contents'] : array()) as $c) {
                $contents[] = array('type' => isset($c['type']) ? $c['type'] : '', 'submitted' => isset($c['submitted']) ? (int) $c['submitted'] : null, 'indexed' => isset($c['indexed']) ? (int) $c['indexed'] : null);
            }
            $items[] = array(
                'path' => isset($s['path']) ? $s['path'] : '', 'type' => isset($s['type']) ? $s['type'] : '', 'is_index' => !empty($s['isSitemapsIndex']), 'is_pending' => !empty($s['isPending']),
                'last_submitted' => isset($s['lastSubmitted']) ? $s['lastSubmitted'] : null, 'last_downloaded' => isset($s['lastDownloaded']) ? $s['lastDownloaded'] : null,
                'errors' => isset($s['errors']) ? (int) $s['errors'] : 0, 'warnings' => isset($s['warnings']) ? (int) $s['warnings'] : 0, 'contents' => $contents,
            );
        }
        return array('sitemaps' => $items, 'count' => count($items), 'note' => 'گوگل شمارش «indexed» سایت‌مپ‌ها را دیگر به‌طور مطمئن برنمی‌گرداند؛ برای وضعیت ایندکس از گزارش بررسی URL استفاده کنید.');
    }

    public function properties_report() {
        $data = $this->google->list_sites();
        if (is_wp_error($data)) { return $data; }
        $items = array();
        foreach ((isset($data['siteEntry']) ? $data['siteEntry'] : array()) as $e) { $items[] = array('site_url' => isset($e['siteUrl']) ? $e['siteUrl'] : '', 'permission' => isset($e['permissionLevel']) ? $e['permissionLevel'] : ''); }
        $configured = $this->property();
        $match = false; foreach ($items as $i) { if ($i['site_url'] === $configured) { $match = true; } }
        return array('configured_property' => $configured, 'configured_property_found' => $match, 'properties' => $items, 'hint' => $match ? '' : 'Property واردشده دقیقاً با هیچ‌کدام از Propertyهای حساب مطابقت ندارد. برای Domain property از قالب sc-domain:example.com و برای URL-prefix از آدرس کامل با اسلش پایانی استفاده کنید.');
    }

    public function https_report() {
        $home = home_url('/');
        $parts = wp_parse_url($home);
        $host = isset($parts['host']) ? $parts['host'] : '';
        $out = array('site_url' => $home, 'homepage_is_https' => (isset($parts['scheme']) && $parts['scheme'] === 'https'));
        $https = wp_remote_get('https://' . $host . '/', array('timeout' => 15, 'redirection' => 0, 'sslverify' => true));
        if (is_wp_error($https)) { $out['https_homepage'] = array('ok' => false, 'error' => $https->get_error_message()); }
        else { $out['https_homepage'] = array('ok' => true, 'status_code' => (int) wp_remote_retrieve_response_code($https)); }
        $http = wp_remote_get('http://' . $host . '/', array('timeout' => 15, 'redirection' => 0));
        if (is_wp_error($http)) { $out['http_to_https_redirect'] = array('ok' => null, 'error' => $http->get_error_message()); }
        else {
            $code = (int) wp_remote_retrieve_response_code($http);
            $loc = (string) wp_remote_retrieve_header($http, 'location');
            $out['http_to_https_redirect'] = array('ok' => (in_array($code, array(301, 308), true) && stripos($loc, 'https://') === 0), 'status_code' => $code, 'location' => $loc, 'note' => in_array($code, array(302, 303, 307), true) ? 'ریدایرکت موقت است؛ برای سئو بهتر است 301 باشد.' : '');
        }
        $hsts = is_wp_error($https) ? '' : (string) wp_remote_retrieve_header($https, 'strict-transport-security');
        $out['hsts_header'] = $hsts !== '' ? $hsts : null;
        $out['from_inspected_urls'] = $this->https_from_db();
        return $out;
    }

    private function origin() {
        $parts = wp_parse_url(home_url('/'));
        return (isset($parts['scheme']) ? $parts['scheme'] : 'https') . '://' . (isset($parts['host']) ? $parts['host'] : '');
    }

    private function crux_request($body) {
        $key = EACM_Security::secret('google_api_key_enc');
        if (!$key) { return new WP_Error('eacm_crux_key', 'برای Core Web Vitals باید API Key گوگل (با فعال‌بودن Chrome UX Report API) در تنظیمات افزونه ذخیره شود.'); }
        $response = wp_remote_post(add_query_arg('key', rawurlencode($key), self::CRUX_ENDPOINT), array('timeout' => 25, 'headers' => array('Content-Type' => 'application/json'), 'body' => wp_json_encode($body)));
        if (is_wp_error($response)) { return $response; }
        $code = (int) wp_remote_retrieve_response_code($response);
        $json = json_decode(wp_remote_retrieve_body($response), true);
        if ($code === 404) { return array('_no_data' => true); }
        if ($code < 200 || $code >= 300 || !is_array($json)) {
            $msg = is_array($json) && isset($json['error']['message']) ? $json['error']['message'] : 'خطای CrUX (HTTP ' . $code . ').';
            return new WP_Error('eacm_crux_http', $msg, array('status' => $code));
        }
        return $json;
    }

    public function cwv_for($target, $is_url, $form_factor) {
        $cache = 'eacm_cwv_' . md5($target . '|' . ($is_url ? 'u' : 'o') . '|' . $form_factor);
        $hit = get_transient($cache);
        if (is_array($hit)) { return $hit; }
        $body = array(($is_url ? 'url' : 'origin') => $target);
        if ($form_factor !== 'ALL') { $body['formFactor'] = $form_factor; }
        $data = $this->crux_request($body);
        if (is_wp_error($data)) { return $data; }
        $result = !empty($data['_no_data'])
            ? array('target' => $target, 'form_factor' => $form_factor, 'cwv_status' => 'no_data', 'metrics' => array(), 'note' => 'گوگل برای این مورد داده کاربران واقعی کافی ندارد.')
            : array_merge(array('target' => $target, 'form_factor' => $form_factor), self::parse_crux($data));
        set_transient($cache, $result, 6 * HOUR_IN_SECONDS);
        return $result;
    }

    /** Origin-level (and optionally top-page) Core Web Vitals from the Chrome UX Report. */
    public function cwv_report($include_pages = false, $pages_limit = 10) {
        $out = array('source' => 'Chrome UX Report (داده کاربران واقعی، ۲۸ روز گذشته)', 'origin' => $this->origin(), 'origin_results' => array(), 'pages' => array());
        foreach (array('PHONE', 'DESKTOP') as $ff) {
            $r = $this->cwv_for($this->origin(), false, $ff);
            if (is_wp_error($r)) { return $r; }
            $out['origin_results'][$ff] = $r;
        }
        if ($include_pages) {
            $pages_limit = max(1, min(20, (int) $pages_limit));
            $to = gmdate('Y-m-d', time() - 3 * DAY_IN_SECONDS); $from = gmdate('Y-m-d', time() - 30 * DAY_IN_SECONDS);
            $top = $this->google->run_gsc_query(array('page'), $from, $to, 250);
            if (is_wp_error($top)) { $out['pages_error'] = $top->get_error_message(); return $out; }
            $rows = $top['rows'];
            usort($rows, function($a, $b) { return $b['clicks'] <=> $a['clicks']; });
            $seen = 0;
            foreach ($rows as $row) {
                if ($seen >= $pages_limit) { break; }
                $res = $this->cwv_for($row['page'], true, 'PHONE');
                if (is_wp_error($res)) { $out['pages_error'] = $res->get_error_message(); break; }
                $res['clicks'] = $row['clicks'];
                $out['pages'][] = $res; $seen++;
            }
        }
        $out['thresholds'] = array('LCP' => 'good ≤ 2500ms, poor > 4000ms', 'INP' => 'good ≤ 200ms, poor > 500ms', 'CLS' => 'good ≤ 0.1, poor > 0.25', 'FCP' => 'good ≤ 1800ms', 'TTFB' => 'good ≤ 800ms');
        $out['note'] = 'گزارش Core Web Vitals سرچ کنسول API ندارد؛ این اعداد از Chrome UX Report (همان منبع داده گوگل) گرفته می‌شوند. URLهایی با ترافیک کم داده ندارند.';
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* AJAX (admin screen)                                                 */
    /* ------------------------------------------------------------------ */

    private function check_ajax() {
        if (!current_user_can('manage_options')) { wp_send_json_error(array('message' => 'دسترسی غیرمجاز.'), 403); }
        check_ajax_referer('eacm_index_nonce', 'nonce');
    }

    public function ajax_sync() {
        $this->check_ajax();
        $result = $this->sync_queue(true, true);
        if (is_wp_error($result)) { EACM_Security::log('index', 'error', $result->get_error_message()); wp_send_json_error(array('message' => $result->get_error_message())); }
        EACM_Security::log('index', 'success', 'فهرست URL همگام شد: ' . $result['total_in_queue'] . ' آدرس.');
        wp_send_json_success($result);
    }

    public function ajax_step() {
        $this->check_ajax();
        $result = $this->process_batch(15, 7, 25);
        if (is_wp_error($result)) { wp_send_json_error(array('message' => $result->get_error_message())); }
        wp_send_json_success($result);
    }

    public function ajax_live() {
        $this->check_ajax();
        $what = isset($_POST['what']) && is_scalar($_POST['what']) ? sanitize_key(wp_unslash($_POST['what'])) : '';
        if ($what === 'sitemaps') { $r = $this->sitemaps_report(); }
        elseif ($what === 'https') { $r = $this->https_report(); }
        elseif ($what === 'cwv') { $r = $this->cwv_report(true, 10); }
        elseif ($what === 'properties') { $r = $this->properties_report(); }
        else { wp_send_json_error(array('message' => 'درخواست نامعتبر.'), 400); }
        if (is_wp_error($r)) { wp_send_json_error(array('message' => $r->get_error_message())); }
        wp_send_json_success($r);
    }

    public function ajax_reset() {
        $this->check_ajax();
        $this->reset_queue();
        wp_send_json_success(array('message' => 'فهرست و نتایج بررسی پاک شد.'));
    }
}
