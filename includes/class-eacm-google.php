<?php
if (!defined('ABSPATH')) { exit; }

class EACM_Google {
    const AUTH_ENDPOINT = 'https://accounts.google.com/o/oauth2/v2/auth';
    const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    const GA_ENDPOINT = 'https://analyticsdata.googleapis.com/v1beta/properties/';
    const GSC_ENDPOINT = 'https://searchconsole.googleapis.com/webmasters/v3/sites/';
    const GSC_SITES_ENDPOINT = 'https://searchconsole.googleapis.com/webmasters/v3/sites';
    const INSPECT_ENDPOINT = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

    public function redirect_uri() {
        return admin_url('admin-post.php?action=eacm_google_callback');
    }

    public function is_connected() {
        return (bool) EACM_Security::secret('google_refresh_token_enc');
    }

    public function connect_url() {
        $s = EACM_Security::settings();
        if (empty($s['google_client_id']) || !EACM_Security::secret('google_client_secret_enc')) {
            return new WP_Error('eacm_google_config', 'ابتدا Client ID و Client Secret گوگل را ذخیره کنید.');
        }
        $state = wp_generate_password(40, false, false);
        set_transient('eacm_google_state_' . get_current_user_id(), $state, 10 * MINUTE_IN_SECONDS);
        $params = array(
            'client_id' => $s['google_client_id'],
            'redirect_uri' => $this->redirect_uri(),
            'response_type' => 'code',
            'scope' => 'https://www.googleapis.com/auth/analytics.readonly https://www.googleapis.com/auth/webmasters.readonly',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
        );
        return add_query_arg($params, self::AUTH_ENDPOINT);
    }

    public function handle_callback() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        $state = isset($_GET['state']) && is_scalar($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
        $expected = get_transient('eacm_google_state_' . get_current_user_id());
        delete_transient('eacm_google_state_' . get_current_user_id());
        if (!$state || !$expected || !hash_equals($expected, $state)) {
            EACM_Security::redirect_notice('اعتبارسنجی OAuth ناموفق بود. دوباره اتصال را آغاز کنید.', 'error');
        }
        $oauth_error = isset($_GET['error']) && is_scalar($_GET['error']) ? sanitize_text_field(wp_unslash($_GET['error'])) : '';
        if ('' !== $oauth_error) {
            EACM_Security::redirect_notice('گوگل اتصال را نپذیرفت: ' . $oauth_error, 'error');
        }
        $code = isset($_GET['code']) && is_scalar($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
        if (!$code) { EACM_Security::redirect_notice('کد مجوز گوگل دریافت نشد.', 'error'); }
        $s = EACM_Security::settings();
        $secret = EACM_Security::secret('google_client_secret_enc');
        $response = wp_remote_post(self::TOKEN_ENDPOINT, array(
            'timeout' => 25,
            'headers' => array('Content-Type' => 'application/x-www-form-urlencoded'),
            'body' => array(
                'code' => $code,
                'client_id' => $s['google_client_id'],
                'client_secret' => $secret,
                'redirect_uri' => $this->redirect_uri(),
                'grant_type' => 'authorization_code',
            ),
        ));
        $body = $this->decode_response($response);
        if (is_wp_error($body) || empty($body['access_token'])) {
            $msg = is_wp_error($body) ? $body->get_error_message() : (isset($body['error_description']) ? $body['error_description'] : 'پاسخ نامعتبر از گوگل.');
            EACM_Security::log('google_oauth', 'error', $msg);
            EACM_Security::redirect_notice('اتصال گوگل ناموفق بود: ' . $msg, 'error');
        }
        $s['google_access_token_enc'] = EACM_Security::encrypt($body['access_token']);
        if (!empty($body['refresh_token'])) { $s['google_refresh_token_enc'] = EACM_Security::encrypt($body['refresh_token']); }
        $s['google_token_expires'] = time() + (int) (isset($body['expires_in']) ? $body['expires_in'] : 3600) - 60;
        update_option(EACM_OPTION, $s, false);
        EACM_Security::log('google_oauth', 'success', 'حساب گوگل با موفقیت متصل شد.');
        EACM_Security::redirect_notice('حساب گوگل متصل شد. اکنون می‌توانید اتصال را آزمایش کنید.');
    }

    public function disconnect() {
        if (!current_user_can('manage_options')) { return; }
        $s = EACM_Security::settings();
        $s['google_access_token_enc'] = '';
        $s['google_refresh_token_enc'] = '';
        $s['google_token_expires'] = 0;
        update_option(EACM_OPTION, $s, false);
    }

    private function access_token() {
        $s = EACM_Security::settings();
        $token = EACM_Security::secret('google_access_token_enc');
        if ($token && !empty($s['google_token_expires']) && (int) $s['google_token_expires'] > time() + 60) { return $token; }
        $refresh = EACM_Security::secret('google_refresh_token_enc');
        $client_secret = EACM_Security::secret('google_client_secret_enc');
        if (!$refresh || empty($s['google_client_id']) || !$client_secret) {
            return new WP_Error('eacm_google_not_connected', 'اتصال گوگل برقرار نیست یا Refresh Token وجود ندارد.');
        }
        $response = wp_remote_post(self::TOKEN_ENDPOINT, array(
            'timeout' => 25,
            'headers' => array('Content-Type' => 'application/x-www-form-urlencoded'),
            'body' => array(
                'client_id' => $s['google_client_id'],
                'client_secret' => $client_secret,
                'refresh_token' => $refresh,
                'grant_type' => 'refresh_token',
            ),
        ));
        $body = $this->decode_response($response);
        if (is_wp_error($body) || empty($body['access_token'])) {
            return is_wp_error($body) ? $body : new WP_Error('eacm_google_refresh', isset($body['error_description']) ? $body['error_description'] : 'تازه‌سازی توکن گوگل ناموفق بود.');
        }
        $s['google_access_token_enc'] = EACM_Security::encrypt($body['access_token']);
        $s['google_token_expires'] = time() + (int) (isset($body['expires_in']) ? $body['expires_in'] : 3600) - 60;
        update_option(EACM_OPTION, $s, false);
        return $body['access_token'];
    }

    private function decode_response($response) {
        if (is_wp_error($response)) { return $response; }
        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300 || !is_array($body)) {
            $message = is_array($body) && isset($body['error']['message']) ? $body['error']['message'] : 'خطای ارتباط با سرویس گوگل (HTTP ' . (int) $code . ').';
            return new WP_Error('eacm_google_http', $message, array('status' => $code, 'body' => $body));
        }
        return $body;
    }

    private function api_request($url, $method = 'GET', $body = null) {
        $token = $this->access_token();
        if (is_wp_error($token)) { return $token; }
        $args = array('method' => $method, 'timeout' => 45, 'headers' => array('Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'));
        if ($body !== null) { $args['headers']['Content-Type'] = 'application/json'; $args['body'] = wp_json_encode($body); }
        $response = wp_remote_request($url, $args);
        return $this->decode_response($response);
    }

    public function run_ga4_report($dimensions, $metrics, $from, $to, $max_rows = 100000) {
        $s = EACM_Security::settings();
        $property = preg_replace('/[^0-9]/', '', isset($s['ga4_property_id']) ? $s['ga4_property_id'] : '');
        if (!$property) { return new WP_Error('eacm_ga4_property', 'شناسه Property در GA4 وارد نشده است.'); }
        $rows = array(); $offset = 0; $page_size = 100000; $pages = 0;
        do {
            $body = array(
                'dateRanges' => array(array('startDate' => $from, 'endDate' => $to)),
                'dimensions' => array_map(function($v){ return array('name' => $v); }, $dimensions),
                'metrics' => array_map(function($v){ return array('name' => $v); }, $metrics),
                'limit' => (string) min($page_size, $max_rows - $offset),
                'offset' => (string) $offset,
                'keepEmptyRows' => true,
                'returnPropertyQuota' => true,
            );
            $data = $this->api_request(self::GA_ENDPOINT . $property . ':runReport', 'POST', $body);
            if (is_wp_error($data)) { return $data; }
            $dheaders = isset($data['dimensionHeaders']) ? wp_list_pluck($data['dimensionHeaders'], 'name') : array();
            $mheaders = isset($data['metricHeaders']) ? wp_list_pluck($data['metricHeaders'], 'name') : array();
            $page_rows = isset($data['rows']) && is_array($data['rows']) ? $data['rows'] : array();
            foreach ($page_rows as $row) {
                $item = array();
                foreach ($dheaders as $i => $name) { $item[$name] = isset($row['dimensionValues'][$i]['value']) ? $row['dimensionValues'][$i]['value'] : ''; }
                foreach ($mheaders as $i => $name) { $item[$name] = isset($row['metricValues'][$i]['value']) ? $row['metricValues'][$i]['value'] : ''; }
                $rows[] = $item;
            }
            $got = count($page_rows); $offset += $got; $pages++;
            if ($got < $page_size || $offset >= $max_rows || $pages >= 4) { break; }
        } while (true);
        return array('rows' => $rows, 'metadata' => array('row_count' => count($rows), 'row_count_total' => isset($data['rowCount']) ? (int) $data['rowCount'] : count($rows), 'truncated' => isset($data['rowCount']) && (int) $data['rowCount'] > count($rows)));
    }

    /**
     * Search Analytics query.
     * $opts: searchType (web|image|video|news|discover|googleNews), dataState (final|all),
     *        filters (array of array(dimension, operator, expression)).
     * Note: "searchAppearance" cannot be combined with other dimensions in the API.
     */
    public function run_gsc_query($dimensions, $from, $to, $max_rows = 100000, $opts = array()) {
        $s = EACM_Security::settings();
        $site = isset($s['gsc_site_url']) ? trim($s['gsc_site_url']) : '';
        if (!$site) { return new WP_Error('eacm_gsc_site', 'آدرس Property در Search Console وارد نشده است.'); }
        $dimensions = array_values($dimensions);
        if (in_array('searchAppearance', $dimensions, true) && count($dimensions) > 1) {
            return new WP_Error('eacm_gsc_dimensions', 'بعد searchAppearance را فقط می‌توان به‌تنهایی درخواست کرد.');
        }
        $url = self::GSC_ENDPOINT . rawurlencode($site) . '/searchAnalytics/query';
        $search_type = isset($opts['searchType']) && in_array($opts['searchType'], array('web', 'image', 'video', 'news', 'discover', 'googleNews'), true) ? $opts['searchType'] : 'web';
        $data_state = isset($opts['dataState']) && in_array($opts['dataState'], array('final', 'all'), true) ? $opts['dataState'] : 'final';
        $rows = array(); $start = 0; $page_size = 25000; $pages = 0;
        do {
            $body = array('startDate' => $from, 'endDate' => $to, 'dimensions' => $dimensions, 'rowLimit' => min($page_size, $max_rows - $start), 'startRow' => $start, 'dataState' => $data_state, 'searchType' => $search_type);
            if (!empty($opts['filters']) && is_array($opts['filters'])) {
                $filters = array();
                foreach ($opts['filters'] as $f) { $filters[] = array('dimension' => $f[0], 'operator' => $f[1], 'expression' => $f[2]); }
                $body['dimensionFilterGroups'] = array(array('groupType' => 'and', 'filters' => $filters));
            }
            $data = $this->api_request($url, 'POST', $body);
            if (is_wp_error($data)) { return $data; }
            $page_rows = isset($data['rows']) && is_array($data['rows']) ? $data['rows'] : array();
            foreach ($page_rows as $row) {
                $item = array();
                foreach ($dimensions as $i => $dim) { $item[$dim] = isset($row['keys'][$i]) ? $row['keys'][$i] : ''; }
                $item['clicks'] = isset($row['clicks']) ? $row['clicks'] : 0;
                $item['impressions'] = isset($row['impressions']) ? $row['impressions'] : 0;
                $item['ctr'] = isset($row['ctr']) ? $row['ctr'] : 0;
                $item['position'] = isset($row['position']) ? $row['position'] : 0;
                $rows[] = $item;
            }
            $got = count($page_rows); $start += $got; $pages++;
            if ($got < $page_size || $start >= $max_rows || $pages >= 4) { break; }
        } while (true);
        return array('rows' => $rows, 'metadata' => array('row_count' => count($rows), 'search_type' => $search_type, 'data_state' => $data_state, 'truncated' => $pages >= 4 && count($rows) >= $max_rows));
    }

    /** URL Inspection API: index status, canonical, robots, rich results for one URL. */
    public function inspect_url($url, $site_url = '') {
        if ($site_url === '') { $s = EACM_Security::settings(); $site_url = isset($s['gsc_site_url']) ? trim($s['gsc_site_url']) : ''; }
        if ($site_url === '') { return new WP_Error('eacm_gsc_site', 'آدرس Property در Search Console وارد نشده است.'); }
        return $this->api_request(self::INSPECT_ENDPOINT, 'POST', array('inspectionUrl' => $url, 'siteUrl' => $site_url, 'languageCode' => 'en-US'));
    }

    /** Properties the connected Google account can access. */
    public function list_sites() {
        return $this->api_request(self::GSC_SITES_ENDPOINT, 'GET');
    }

    /** Sitemaps submitted for the configured property (with errors/warnings). */
    public function list_sitemaps() {
        $s = EACM_Security::settings();
        $site = isset($s['gsc_site_url']) ? trim($s['gsc_site_url']) : '';
        if (!$site) { return new WP_Error('eacm_gsc_site', 'آدرس Property در Search Console وارد نشده است.'); }
        return $this->api_request(self::GSC_ENDPOINT . rawurlencode($site) . '/sitemaps', 'GET');
    }

    public function test_connection() {
        $from = gmdate('Y-m-d', time() - 7 * DAY_IN_SECONDS);
        $to = gmdate('Y-m-d', time() - 3 * DAY_IN_SECONDS);
        $ga = $this->run_ga4_report(array('date'), array('sessions'), $from, $to, 100);
        if (is_wp_error($ga)) { return $ga; }
        $gsc = $this->run_gsc_query(array('date'), $from, $to, 100);
        if (is_wp_error($gsc)) { return $gsc; }
        $property_hint = '';
        $sites = $this->list_sites();
        if (!is_wp_error($sites)) {
            $settings = EACM_Security::settings();
            $configured = isset($settings['gsc_site_url']) ? trim($settings['gsc_site_url']) : '';
            $found = false;
            foreach ((isset($sites['siteEntry']) ? $sites['siteEntry'] : array()) as $entry) { if (isset($entry['siteUrl']) && $entry['siteUrl'] === $configured) { $found = true; } }
            if (!$found) { $property_hint = 'هشدار: Property واردشده دقیقاً در حساب گوگل پیدا نشد؛ برای Domain property از sc-domain:example.com استفاده کنید.'; }
        }
        return array('ga4_rows' => count($ga['rows']), 'gsc_rows' => count($gsc['rows']), 'property_hint' => $property_hint);
    }
}
