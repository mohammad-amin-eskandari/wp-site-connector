<?php
if (!defined('ABSPATH')) { exit; }

class EACM_Exporter {
    private $google;
    private $index;
    public function __construct($google, $index = null) {
        $this->google = $google;
        $this->index = $index;
        add_action('wp_ajax_eacm_export_start', array($this, 'ajax_start'));
        add_action('wp_ajax_eacm_export_step', array($this, 'ajax_step'));
        add_action('wp_ajax_eacm_export_download', array($this, 'ajax_download'));
        add_action('wp_ajax_eacm_export_cancel', array($this, 'ajax_cancel'));
    }

    private function zip_supported() {
        return class_exists('ZipArchive');
    }

    /** Initialize WordPress filesystem and require local access for ZipArchive. */
    private function filesystem() {
        global $wp_filesystem;
        if (!function_exists('WP_Filesystem')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if (empty($wp_filesystem)) {
            WP_Filesystem();
        }
        if (empty($wp_filesystem) || !is_a($wp_filesystem, 'WP_Filesystem_Direct')) {
            return false;
        }
        return $wp_filesystem;
    }

    /** Create an unguessable, access-protected working directory in uploads. */
    private function create_job_directory() {
        $filesystem = $this->filesystem();
        if (!$filesystem) {
            return new WP_Error('eacm_filesystem_unavailable', 'برای ساخت گزارش، دسترسی مستقیم و امن فایل‌سیستم وردپرس لازم است. روش فایل‌سیستم هاست را روی Direct قرار دهید.');
        }

        $uploads = wp_upload_dir();
        if (!empty($uploads['error']) || empty($uploads['basedir'])) {
            return new WP_Error('eacm_upload_directory', 'پوشه بارگذاری وردپرس در دسترس نیست. تنظیمات پوشه uploads را بررسی کنید.');
        }

        try {
            $random_name = bin2hex(random_bytes(16));
        } catch (Exception $exception) {
            $random_name = strtolower(wp_generate_password(32, false, false));
        }

        $directory = trailingslashit($uploads['basedir']) . 'eacm-private-' . $random_name;
        if (!$filesystem->mkdir($directory, FS_CHMOD_DIR)) {
            return new WP_Error('eacm_temp_directory', 'ساخت پوشه خصوصی گزارش در uploads ناموفق بود.');
        }

        $index_written = $filesystem->put_contents(trailingslashit($directory) . 'index.php', '', FS_CHMOD_FILE);
        $rules = "Options -Indexes\nDeny from all\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n";
        $rules_written = $filesystem->put_contents(trailingslashit($directory) . '.htaccess', $rules, FS_CHMOD_FILE);
        if (!$index_written || !$rules_written) {
            $filesystem->delete($directory, true);
            return new WP_Error('eacm_temp_protection', 'ایمن‌سازی پوشه موقت گزارش ناموفق بود.');
        }
        return $directory;
    }

    private function write_file($path, $contents) {
        $filesystem = $this->filesystem();
        if (!$filesystem) { return false; }
        return $filesystem->put_contents($path, (string) $contents, FS_CHMOD_FILE);
    }

    private function csv_to_string($headers, $rows, $include_header) {
        $stream = fopen('php://memory', 'r+');
        if (!$stream) { return false; }
        if ($include_header) {
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, $headers, ',', '"', '\\');
        }
        foreach ($rows as $row) {
            $line = array();
            foreach ($headers as $key) {
                $line[] = isset($row[$key]) ? $this->csv_cell($row[$key]) : '';
            }
            fputcsv($stream, $line, ',', '"', '\\');
        }
        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);
        return false === $contents ? false : $contents;
    }

    private function check_ajax() {
        if (!current_user_can('manage_options')) { wp_send_json_error(array('message' => 'دسترسی غیرمجاز.'), 403); }
        check_ajax_referer('eacm_export_nonce', 'nonce');
    }

    public function ajax_start() {
        $this->check_ajax();
        $days = isset($_POST['days']) && is_scalar($_POST['days']) ? absint(wp_unslash($_POST['days'])) : 365;
        if (!in_array($days, array(7, 30, 90, 365, 480), true)) { $days = 365; }
        $inspect_limit = isset($_POST['inspect_limit']) && is_scalar($_POST['inspect_limit']) ? absint(wp_unslash($_POST['inspect_limit'])) : 0;
        if (!in_array($inspect_limit, array(0, 200, 500, 1000), true)) { $inspect_limit = 0; }
        $tz = wp_timezone();
        $end = new DateTimeImmutable('yesterday', $tz);
        $start = $end->modify('-' . ($days - 1) . ' days');
        $from = $start->format('Y-m-d'); $to = $end->format('Y-m-d');
        if (!$this->zip_supported()) { wp_send_json_error(array('message' => 'ساخت ZIP در این هاست پشتیبانی نمی‌شود. برای دریافت گزارش ZIP، افزونه PHP ZipArchive را فعال کنید؛ فایل‌های داده بدون ZIP ساخته نمی‌شوند.'), 400); }

        $dir = $this->create_job_directory();
        if (is_wp_error($dir)) { wp_send_json_error(array('message' => $dir->get_error_message()), 500); }
        $job_id = 'eacm_' . get_current_user_id() . '_' . strtolower(wp_generate_password(12, false, false));
        $tasks = array(
            array('type' => 'ga4', 'name' => 'ga4_daily'),
            array('type' => 'ga4', 'name' => 'ga4_channels'),
            array('type' => 'ga4', 'name' => 'ga4_sources'),
            array('type' => 'ga4', 'name' => 'ga4_landing_pages'),
            array('type' => 'ga4', 'name' => 'ga4_pages'),
            array('type' => 'ga4', 'name' => 'ga4_events'),
            array('type' => 'ga4', 'name' => 'ga4_devices'),
            array('type' => 'ga4', 'name' => 'ga4_countries'),
            array('type' => 'gsc', 'name' => 'gsc_daily'),
            array('type' => 'gsc', 'name' => 'gsc_queries'),
            array('type' => 'gsc', 'name' => 'gsc_pages'),
            array('type' => 'gsc', 'name' => 'gsc_query_pages'),
            array('type' => 'gsc', 'name' => 'gsc_devices'),
            array('type' => 'gsc', 'name' => 'gsc_countries'),
            array('type' => 'gsc', 'name' => 'gsc_search_appearance'),
            array('type' => 'gsc', 'name' => 'gsc_search_types'),
            array('type' => 'gsc', 'name' => 'gsc_sitemaps'),
            array('type' => 'index', 'name' => 'index_sync'),
            array('type' => 'index', 'name' => 'index_inspect'),
            array('type' => 'index', 'name' => 'index_report'),
            array('type' => 'index', 'name' => 'cwv_report'),
            array('type' => 'index', 'name' => 'https_report'),
            array('type' => 'sales', 'name' => 'sales'),
            array('type' => 'events', 'name' => 'site_events'),
            array('type' => 'finalize', 'name' => 'finalize'),
        );
        $job = array(
            'id' => $job_id, 'user_id' => get_current_user_id(), 'dir' => $dir,
            'from' => $from, 'to' => $to, 'days' => $days, 'timezone' => wp_timezone_string(), 'started_at' => current_time('mysql'),
            'tasks' => $tasks, 'index' => 0, 'status' => 'running', 'message' => 'آماده‌سازی گزارش',
            'sources' => array('ga4' => 'pending', 'gsc' => 'pending', 'woocommerce' => 'pending', 'site_events' => 'pending', 'index_inspection' => 'pending', 'core_web_vitals' => 'pending'),
            'inspect_limit' => $inspect_limit, 'inspect_done' => 0,
            'files' => array(), 'notes' => array(), 'sales_page' => 1,
            'sales_agg' => array(), 'sales_products' => array(), 'sales_categories' => array(), 'sales_channels' => array(),
            'error_count' => 0,
        );
        $headers = $this->headers();
        foreach ($headers as $file => $cols) {
            if (!$this->write_csv($dir . '/' . $file, $cols, array(), true)) {
                $this->remove_dir($dir);
                wp_send_json_error(array('message' => 'ایجاد فایل‌های اولیه گزارش ناموفق بود. دسترسی نوشتن پوشه uploads را بررسی کنید.'), 500);
            }
        }
        set_transient('eacm_export_' . $job_id, $job, 6 * HOUR_IN_SECONDS);
        wp_send_json_success(array('job_id' => $job_id, 'message' => 'گزارش ایجاد شد و دریافت اطلاعات آغاز می‌شود.', 'total' => count($tasks)));
    }

    public function ajax_step() {
        $this->check_ajax();
        $job_id = isset($_POST['job_id']) && is_scalar($_POST['job_id']) ? sanitize_text_field(wp_unslash($_POST['job_id'])) : '';
        $job = get_transient('eacm_export_' . $job_id);
        if (!$job || !is_array($job) || (int) $job['user_id'] !== get_current_user_id()) { wp_send_json_error(array('message' => 'گزارش پیدا نشد یا منقضی شده است.'), 404); }
        if ($job['status'] === 'complete') { wp_send_json_success($this->job_response($job)); }
        if ($job['status'] !== 'running') { wp_send_json_error(array('message' => 'گزارش در حال اجرا نیست.'), 400); }

        @set_time_limit(45);
        $task = isset($job['tasks'][$job['index']]) ? $job['tasks'][$job['index']] : null;
        if (!$task) { $job['status'] = 'failed'; $job['message'] = 'مراحل گزارش به پایان نرسیدند.'; set_transient('eacm_export_' . $job_id, $job, 6 * HOUR_IN_SECONDS); wp_send_json_error(array('message' => $job['message'])); }
        $result = $this->process_task($job, $task);
        if (is_wp_error($result)) {
            $job['error_count']++;
            if (count($job['notes']) < 60) { $job['notes'][] = $task['name'] . ': ' . $result->get_error_message(); }
            $this->mark_source_error($job, $task['type']);
            EACM_Security::log($task['type'], 'error', $task['name'] . ': ' . $result->get_error_message());
            if ($task['type'] === 'finalize') {
                $job['status'] = 'failed';
                $job['message'] = 'ساخت فایل ZIP نهایی ناموفق بود: ' . $result->get_error_message();
            } else {
                $job['index']++;
                $job['message'] = 'یک بخش با خطا مواجه شد؛ سایر بخش‌ها ادامه پیدا می‌کنند.';
            }
        } elseif ($result === true) {
            $job['index']++;
            $job['message'] = 'بخش ' . $task['name'] . ' با موفقیت آماده شد.';
        } else {
            $job['message'] = is_string($result) ? $result : 'در حال دریافت داده...';
        }
        if ($job['index'] >= count($job['tasks'])) {
            $job['status'] = 'complete';
            $job['completed_at'] = current_time('mysql');
        }
        set_transient('eacm_export_' . $job_id, $job, 6 * HOUR_IN_SECONDS);
        wp_send_json_success($this->job_response($job));
    }

    private function job_response($job) {
        $total = count($job['tasks']);
        $fraction = (float) $job['index'];
        if (isset($job['tasks'][$job['index']]['type']) && $job['tasks'][$job['index']]['type'] === 'sales') { $fraction += min(0.9, max(0, ((int) $job['sales_page'] - 1) / 20)); }
        $progress = $total ? (int) floor(($fraction / $total) * 100) : 0;
        if ($job['status'] === 'complete') { $progress = 100; }
        $download = '';
        if ($job['status'] === 'complete' && !empty($job['zip_path']) && file_exists($job['zip_path'])) {
            $download = add_query_arg(array('action' => 'eacm_export_download', 'job_id' => rawurlencode($job['id']), '_wpnonce' => wp_create_nonce('eacm_download_' . $job['id'])), admin_url('admin-ajax.php'));
        }
        return array('status' => $job['status'], 'progress' => $progress, 'index' => $job['index'], 'total' => $total, 'message' => $job['message'], 'download_url' => $download, 'errors' => $job['error_count'], 'notes' => array_slice($job['notes'], -5));
    }

    private function mark_source_success(&$job, $source) {
        $current = isset($job['sources'][$source]) ? $job['sources'][$source] : 'pending';
        if ($current === 'error' || $current === 'partial') { $job['sources'][$source] = 'partial'; }
        elseif ($current !== 'not_connected' && $current !== 'no_data') { $job['sources'][$source] = 'success'; }
    }

    private function mark_source_error(&$job, $type) {
        $source = '';
        if ($type === 'ga4') { $source = 'ga4'; }
        elseif ($type === 'gsc') { $source = 'gsc'; }
        elseif ($type === 'sales') { $source = 'woocommerce'; }
        elseif ($type === 'events') { $source = 'site_events'; }
        elseif ($type === 'index') { $source = 'index_inspection'; }
        if ($source) {
            $current = isset($job['sources'][$source]) ? $job['sources'][$source] : 'pending';
            $job['sources'][$source] = ($current === 'success' || $current === 'partial') ? 'partial' : 'error';
        }
    }

    private function process_task(&$job, $task) {
        switch ($task['type']) {
            case 'ga4': return $this->process_ga4($job, $task['name']);
            case 'gsc': return $this->process_gsc($job, $task['name']);
            case 'sales': return $this->process_sales($job);
            case 'events': return $this->process_events($job);
            case 'index': return $this->process_index($job, $task['name']);
            case 'finalize': return $this->finalize($job);
        }
        return new WP_Error('eacm_unknown_task', 'مرحله ناشناخته گزارش.');
    }

    private function process_ga4(&$job, $name) {
        if (!$this->google->is_connected()) { $job['sources']['ga4'] = 'not_connected'; return true; }
        $map = array(
            'ga4_daily' => array(array('date'), array('sessions','activeUsers','newUsers','screenPageViews','engagedSessions','engagementRate','bounceRate','keyEvents','eventCount','averageSessionDuration')),
            'ga4_channels' => array(array('sessionDefaultChannelGroup'), array('sessions','activeUsers','engagedSessions','engagementRate','keyEvents','totalRevenue')),
            'ga4_sources' => array(array('sessionSourceMedium'), array('sessions','activeUsers','engagedSessions','engagementRate','keyEvents','totalRevenue')),
            'ga4_landing_pages' => array(array('landingPage'), array('sessions','activeUsers','engagementRate','keyEvents')),
            'ga4_pages' => array(array('pagePath','pageTitle'), array('screenPageViews','activeUsers','keyEvents')),
            'ga4_events' => array(array('eventName'), array('eventCount','keyEvents','eventValue')),
            'ga4_devices' => array(array('deviceCategory'), array('sessions','activeUsers','engagementRate','keyEvents')),
            'ga4_countries' => array(array('country'), array('sessions','activeUsers','engagementRate','keyEvents')),
        );
        $spec = $map[$name];
        $data = $this->google->run_ga4_report($spec[0], $spec[1], $job['from'], $job['to'], 100000);
        if (is_wp_error($data)) { return $data; }
        if ($name === 'ga4_daily') {
            foreach ($data['rows'] as &$ga_row) {
                if (!empty($ga_row['date']) && preg_match('/^\d{8}$/', $ga_row['date'])) {
                    $ga_row['date'] = substr($ga_row['date'], 0, 4) . '-' . substr($ga_row['date'], 4, 2) . '-' . substr($ga_row['date'], 6, 2);
                }
            }
            unset($ga_row);
        }
        $file = $name . '.csv';
        if (!$this->append_rows($job['dir'] . '/' . $file, $data['rows'], $spec[0], $spec[1])) {
            return new WP_Error('eacm_ga4_write', 'نوشتن فایل گزارش GA4 ناموفق بود.');
        }
        $job['files'][$file] = count($data['rows']);
        $this->mark_source_success($job, 'ga4');
        if (!empty($data['metadata']['truncated'])) { $job['notes'][] = $name . ': سقف ردیف API اعمال شد؛ خروجی ممکن است ناقص باشد.'; }
        return true;
    }

    private function process_gsc(&$job, $name) {
        if (!$this->google->is_connected()) { $job['sources']['gsc'] = 'not_connected'; return true; }
        if ($name === 'gsc_search_appearance') { return $this->process_gsc_appearance($job); }
        if ($name === 'gsc_search_types') { return $this->process_gsc_types($job); }
        if ($name === 'gsc_sitemaps') { return $this->process_gsc_sitemaps($job); }
        $map = array(
            'gsc_daily' => array('date'),
            'gsc_queries' => array('query'),
            'gsc_pages' => array('page'),
            'gsc_query_pages' => array('query','page'),
            'gsc_devices' => array('device'),
            'gsc_countries' => array('country'),
        );
        $dims = $map[$name];
        $data = $this->google->run_gsc_query($dims, $job['from'], $job['to'], 100000);
        if (is_wp_error($data)) { return $data; }
        $file = $name . '.csv';
        if (!$this->append_rows($job['dir'] . '/' . $file, $data['rows'], $dims, array('clicks','impressions','ctr','position'))) {
            return new WP_Error('eacm_gsc_write', 'نوشتن فایل گزارش Search Console ناموفق بود.');
        }
        $job['files'][$file] = count($data['rows']);
        $this->mark_source_success($job, 'gsc');
        if (!empty($data['metadata']['truncated'])) { $job['notes'][] = $name . ': سقف ردیف گزارش اعمال شد؛ داده‌های تفصیلی ممکن است ناقص باشند.'; }
        return true;
    }


    private function process_gsc_appearance(&$job) {
        $data = $this->google->run_gsc_query(array('searchAppearance'), $job['from'], $job['to'], 5000);
        if (is_wp_error($data)) { return $data; }
        $file = 'gsc_search_appearance.csv';
        if (!$this->write_csv($job['dir'] . '/' . $file, array('searchAppearance', 'clicks', 'impressions', 'ctr', 'position'), $data['rows'], true)) { return new WP_Error('eacm_gsc_write', 'نوشتن فایل searchAppearance ناموفق بود.'); }
        $job['files'][$file] = count($data['rows']);
        $this->mark_source_success($job, 'gsc');
        return true;
    }

    private function process_gsc_types(&$job) {
        $rows = array();
        foreach (array('web', 'image', 'video', 'news', 'discover', 'googleNews') as $type) {
            $data = $this->google->run_gsc_query(array('date'), $job['from'], $job['to'], 100000, array('searchType' => $type));
            if (is_wp_error($data)) { $job['notes'][] = 'gsc_search_types (' . $type . '): ' . $data->get_error_message(); continue; }
            foreach ($data['rows'] as $r) { $r['search_type'] = $type; $rows[] = $r; }
        }
        $file = 'gsc_search_types_daily.csv';
        if (!$this->write_csv($job['dir'] . '/' . $file, array('search_type', 'date', 'clicks', 'impressions', 'ctr', 'position'), $rows, true)) { return new WP_Error('eacm_gsc_write', 'نوشتن فایل search types ناموفق بود.'); }
        $job['files'][$file] = count($rows);
        $this->mark_source_success($job, 'gsc');
        return true;
    }

    private function process_gsc_sitemaps(&$job) {
        if (!$this->index) { return true; }
        $data = $this->index->sitemaps_report();
        if (is_wp_error($data)) { return $data; }
        $rows = array();
        foreach ($data['sitemaps'] as $s) {
            $submitted = 0; $indexed = 0; $types = array();
            foreach ($s['contents'] as $c) { $submitted += (int) $c['submitted']; $indexed += (int) $c['indexed']; $types[] = $c['type']; }
            $rows[] = array('path' => $s['path'], 'type' => $s['type'], 'is_index' => $s['is_index'] ? 1 : 0, 'is_pending' => $s['is_pending'] ? 1 : 0, 'errors' => $s['errors'], 'warnings' => $s['warnings'], 'last_submitted' => $s['last_submitted'], 'last_downloaded' => $s['last_downloaded'], 'content_types' => implode('|', $types), 'submitted' => $submitted, 'indexed_reported' => $indexed);
        }
        $file = 'gsc_sitemaps.csv';
        if (!$this->write_csv($job['dir'] . '/' . $file, array('path', 'type', 'is_index', 'is_pending', 'errors', 'warnings', 'last_submitted', 'last_downloaded', 'content_types', 'submitted', 'indexed_reported'), $rows, true)) { return new WP_Error('eacm_gsc_write', 'نوشتن فایل سایت‌مپ‌ها ناموفق بود.'); }
        $job['files'][$file] = count($rows);
        $this->mark_source_success($job, 'gsc');
        return true;
    }

    private function process_index(&$job, $name) {
        if (!$this->index) { return true; }
        if (!$this->google->is_connected()) { $job['sources']['index_inspection'] = 'not_connected'; return true; }
        switch ($name) {
            case 'index_sync':
                if (empty($job['inspect_limit'])) { return true; }
                $result = $this->index->sync_queue(true, true);
                if (is_wp_error($result)) { return $result; }
                if (!empty($result['notes'])) { foreach ($result['notes'] as $n) { if (count($job['notes']) < 60) { $job['notes'][] = 'index_sync: ' . $n; } } }
                return true;
            case 'index_inspect':
                if (empty($job['inspect_limit'])) { return true; }
                $left = (int) $job['inspect_limit'] - (int) $job['inspect_done'];
                if ($left <= 0) { return true; }
                $result = $this->index->process_batch(min(15, $left), 7, 25, false);
                if (is_wp_error($result)) { return $result; }
                $job['inspect_done'] += (int) $result['processed'];
                if (!empty($result['fatal']) || !empty($result['quota_hit'])) {
                    $job['notes'][] = 'index_inspect: ' . (isset($result['message']) ? $result['message'] : 'سهمیه یا خطا؛ بررسی متوقف شد.');
                    return true;
                }
                if ($result['processed'] === 0 || $result['pending'] === 0 || (int) $job['inspect_done'] >= (int) $job['inspect_limit']) { return true; }
                return 'بررسی ایندکس URLها: ' . (int) $job['inspect_done'] . ' از حداکثر ' . (int) $job['inspect_limit'] . ' (باقی‌مانده بررسی‌نشده: ' . (int) $result['pending'] . ')';
            case 'index_report': return $this->write_index_report($job);
            case 'cwv_report': return $this->write_cwv_report($job);
            case 'https_report':
                $data = $this->index->https_report();
                $rows = array();
                $flat = array(
                    'homepage_is_https' => $data['homepage_is_https'] ? 'yes' : 'no',
                    'https_homepage_ok' => !empty($data['https_homepage']['ok']) ? 'yes' : 'no',
                    'https_homepage_error' => isset($data['https_homepage']['error']) ? $data['https_homepage']['error'] : '',
                    'http_to_https_redirect_ok' => isset($data['http_to_https_redirect']['ok']) ? ($data['http_to_https_redirect']['ok'] ? 'yes' : 'no') : 'unknown',
                    'http_redirect_status_code' => isset($data['http_to_https_redirect']['status_code']) ? $data['http_to_https_redirect']['status_code'] : '',
                    'hsts_header' => $data['hsts_header'] ? $data['hsts_header'] : '',
                );
                foreach ($data['from_inspected_urls'] as $k => $v) { $flat[$k] = $v; }
                foreach ($flat as $k => $v) { $rows[] = array('check' => $k, 'value' => $v); }
                if (!$this->write_csv($job['dir'] . '/https_status.csv', array('check', 'value'), $rows, true)) { return new WP_Error('eacm_https_write', 'نوشتن فایل HTTPS ناموفق بود.'); }
                $job['files']['https_status.csv'] = count($rows);
                return true;
        }
        return true;
    }

    private function write_index_report(&$job) {
        $cols = array('url', 'source', 'in_sitemap', 'verdict', 'coverage_state', 'page_fetch_state', 'robots_txt_state', 'indexing_state', 'google_canonical', 'user_canonical', 'last_crawl_time', 'crawled_as', 'sitemaps', 'mobile_verdict', 'amp_verdict', 'rich_verdict', 'rich_errors', 'rich_warnings', 'inspected_at', 'error');
        $path = $job['dir'] . '/index_status_urls.csv';
        if (!$this->write_csv($path, $cols, array(), true)) { return new WP_Error('eacm_index_write', 'نوشتن فایل وضعیت ایندکس ناموفق بود.'); }
        $offset = 0; $total = 0;
        do {
            $rows = $this->index->export_rows($offset, 2000);
            if (!$rows) { break; }
            if (!$this->append_rows($path, $rows, $cols, array())) { return new WP_Error('eacm_index_write', 'نوشتن فایل وضعیت ایندکس ناموفق بود.'); }
            $offset += count($rows); $total += count($rows);
        } while (count($rows) === 2000 && $offset < 60000);
        $job['files']['index_status_urls.csv'] = $total;

        $summary = $this->index->summary(10);
        $state_rows = array();
        foreach ($summary['by_coverage_state'] as $r) { $state_rows[] = array('coverage_state' => $r['coverage_state'], 'label_fa' => $r['label_fa'], 'verdict' => $r['verdict'], 'count' => $r['count'], 'percent' => $r['percent'], 'sample_urls' => isset($r['sample_urls']) ? implode(' | ', $r['sample_urls']) : ''); }
        $this->write_csv($job['dir'] . '/index_status_summary.csv', array('coverage_state', 'label_fa', 'verdict', 'count', 'percent', 'sample_urls'), $state_rows, true);
        $job['files']['index_status_summary.csv'] = count($state_rows);

        $rich = isset($summary['rich_results']) ? $summary['rich_results'] : array('types' => array());
        $rich_rows = array();
        foreach ($rich['types'] as $t) {
            if (empty($t['issues'])) { $rich_rows[] = array('rich_type' => $t['type'], 'urls' => $t['urls'], 'items' => $t['items'], 'valid_items' => $t['valid_items'], 'items_with_errors' => $t['items_with_errors'], 'items_with_warnings' => $t['items_with_warnings'], 'issue_severity' => '', 'issue_message' => '', 'issue_items' => ''); continue; }
            foreach ($t['issues'] as $i) { $rich_rows[] = array('rich_type' => $t['type'], 'urls' => $t['urls'], 'items' => $t['items'], 'valid_items' => $t['valid_items'], 'items_with_errors' => $t['items_with_errors'], 'items_with_warnings' => $t['items_with_warnings'], 'issue_severity' => $i['severity'], 'issue_message' => $i['message'], 'issue_items' => $i['items']); }
        }
        $this->write_csv($job['dir'] . '/rich_results_summary.csv', array('rich_type', 'urls', 'items', 'valid_items', 'items_with_errors', 'items_with_warnings', 'issue_severity', 'issue_message', 'issue_items'), $rich_rows, true);
        $job['files']['rich_results_summary.csv'] = count($rich_rows);
        $job['index_summary'] = array('queue' => $summary['queue'], 'indexed_vs_not' => isset($summary['indexed_vs_not']) ? $summary['indexed_vs_not'] : array());
        if (!empty($summary['queue']['never_inspected'])) { $job['notes'][] = 'index: ' . $summary['queue']['never_inspected'] . ' URL هنوز بررسی نشده است؛ آمار ایندکس فقط URLهای بررسی‌شده را پوشش می‌دهد.'; }
        $job['sources']['index_inspection'] = $summary['queue']['inspected_ok'] > 0 ? 'success' : 'no_data';
        return true;
    }

    private function write_cwv_report(&$job) {
        if (!EACM_Security::secret('google_api_key_enc')) { $job['sources']['core_web_vitals'] = 'not_configured'; $job['notes'][] = 'cwv: Google API Key ذخیره نشده؛ بخش Core Web Vitals رد شد.'; return true; }
        $data = $this->index->cwv_report(true, 15);
        if (is_wp_error($data)) { $job['sources']['core_web_vitals'] = 'error'; return $data; }
        $cols = array('target', 'scope', 'form_factor', 'cwv_status', 'clicks', 'LCP_p75_ms', 'LCP_status', 'INP_p75_ms', 'INP_status', 'CLS_p75', 'CLS_status', 'FCP_p75_ms', 'TTFB_p75_ms', 'LCP_good_pct', 'INP_good_pct', 'CLS_good_pct');
        $rows = array();
        $add = function($r, $scope, $clicks) use (&$rows) {
            $m = isset($r['metrics']) ? $r['metrics'] : array();
            $g = function($name, $k) use ($m) { return isset($m[$name][$k]) ? $m[$name][$k] : ''; };
            $rows[] = array('target' => $r['target'], 'scope' => $scope, 'form_factor' => $r['form_factor'], 'cwv_status' => $r['cwv_status'], 'clicks' => $clicks,
                'LCP_p75_ms' => $g('LCP', 'p75'), 'LCP_status' => $g('LCP', 'status'), 'INP_p75_ms' => $g('INP', 'p75'), 'INP_status' => $g('INP', 'status'), 'CLS_p75' => $g('CLS', 'p75'), 'CLS_status' => $g('CLS', 'status'),
                'FCP_p75_ms' => $g('FCP', 'p75'), 'TTFB_p75_ms' => $g('TTFB', 'p75'), 'LCP_good_pct' => $g('LCP', 'good_pct'), 'INP_good_pct' => $g('INP', 'good_pct'), 'CLS_good_pct' => $g('CLS', 'good_pct'));
        };
        foreach ($data['origin_results'] as $r) { $add($r, 'origin', ''); }
        foreach ($data['pages'] as $r) { $add($r, 'page', isset($r['clicks']) ? $r['clicks'] : ''); }
        if (!$this->write_csv($job['dir'] . '/core_web_vitals.csv', $cols, $rows, true)) { return new WP_Error('eacm_cwv_write', 'نوشتن فایل Core Web Vitals ناموفق بود.'); }
        $job['files']['core_web_vitals.csv'] = count($rows);
        $job['sources']['core_web_vitals'] = 'success';
        return true;
    }

    private function process_sales(&$job) {
        if (!function_exists('wc_get_orders')) {
            if (!$this->write_sales_files($job)) { return new WP_Error('eacm_sales_write', 'نوشتن فایل‌های گزارش فروش ناموفق بود.'); }
            $job['sources']['woocommerce'] = 'not_installed';
            $job['files']['orders_daily.csv'] = 0;
            $job['files']['product_sales.csv'] = 0;
            $job['files']['category_sales.csv'] = 0;
            $job['files']['sales_channels.csv'] = 0;
            return true;
        }
        $page = (int) $job['sales_page'];
        $orders = wc_get_orders(array(
            'limit' => 50,
            'paged' => $page,
            'paginate' => false,
            'orderby' => 'date',
            'order' => 'ASC',
            'date_created' => $job['from'] . '...' . $job['to'],
            'return' => 'objects',
        ));
        if (is_wp_error($orders)) { return $orders; }
        if (!is_array($orders)) { $orders = array(); }
        foreach ($orders as $order) { $this->aggregate_order($job, $order); }
        if (count($orders) >= 50) {
            $job['sales_page']++;
            return 'در حال پردازش سفارش‌های ووکامرس؛ صفحه ' . $page . ' تمام شد.';
        }
        if (!$this->write_sales_files($job)) { return new WP_Error('eacm_sales_write', 'نوشتن فایل‌های گزارش فروش ناموفق بود.'); }
        $this->mark_source_success($job, 'woocommerce');
        $job['files']['orders_daily.csv'] = count($job['sales_agg']);
        $job['files']['product_sales.csv'] = count($job['sales_products']);
        $job['files']['category_sales.csv'] = count($job['sales_categories']);
        $job['files']['sales_channels.csv'] = count($job['sales_channels']);
        return true;
    }

    private function aggregate_order(&$job, $order) {
        if (!is_object($order) || !method_exists($order, 'get_id')) { return; }
        $date_obj = $order->get_date_created();
        if (!$date_obj) { return; }
        $date = $date_obj->date('Y-m-d');
        if (!isset($job['sales_agg'][$date])) { $job['sales_agg'][$date] = array('date' => $date, 'orders' => 0, 'paid_orders' => 0, 'refunded_orders' => 0, 'cancelled_orders' => 0, 'failed_orders' => 0, 'items_subtotal' => 0, 'items_total' => 0, 'discount_total' => 0, 'shipping_total' => 0, 'tax_total' => 0, 'order_total' => 0, 'refund_total' => 0, 'net_received' => 0); }
        $status = $order->get_status();
        $paid = in_array($status, array('processing','completed'), true);
        $revenue_eligible = $paid || $status === 'refunded';
        $job['sales_agg'][$date]['orders']++;
        if ($paid) { $job['sales_agg'][$date]['paid_orders']++; }
        if ($status === 'refunded') { $job['sales_agg'][$date]['refunded_orders']++; }
        if ($status === 'cancelled') { $job['sales_agg'][$date]['cancelled_orders']++; }
        if ($status === 'failed') { $job['sales_agg'][$date]['failed_orders']++; }
        $subtotal = 0; $items_total = 0;
        foreach ($order->get_items('line_item') as $item_id => $item) {
            $qty = (float) $item->get_quantity();
            $line_sub = (float) $item->get_subtotal();
            $line_total = (float) $item->get_total();
            $subtotal += $line_sub; $items_total += $line_total;
            if (!$revenue_eligible) { continue; }
            $product_id = (int) $item->get_product_id();
            $variation_id = (int) $item->get_variation_id();
            $key = $variation_id ? (string) $variation_id : (string) $product_id;
            $product = $variation_id ? wc_get_product($variation_id) : wc_get_product($product_id);
            $sku = $product ? $product->get_sku() : '';
            if (!isset($job['sales_products'][$key])) { $job['sales_products'][$key] = array('product_id' => $product_id, 'variation_id' => $variation_id, 'sku' => $sku, 'product_name' => $item->get_name(), 'quantity' => 0, 'items_subtotal' => 0, 'items_total' => 0, 'discount' => 0, 'refunded_items' => 0); }
            $refunded_item = method_exists($order, 'get_total_refunded_for_item') ? abs((float) $order->get_total_refunded_for_item($item_id)) : 0;
            $job['sales_products'][$key]['quantity'] += $qty;
            $job['sales_products'][$key]['items_subtotal'] += $line_sub;
            $job['sales_products'][$key]['items_total'] += $line_total;
            $job['sales_products'][$key]['discount'] += max(0, $line_sub - $line_total);
            $job['sales_products'][$key]['refunded_items'] += $refunded_item;
            $terms = get_the_terms($product_id, 'product_cat');
            if (!is_wp_error($terms) && is_array($terms)) {
                foreach ($terms as $term) {
                    $cat_key = (string) $term->term_id;
                    if (!isset($job['sales_categories'][$cat_key])) { $job['sales_categories'][$cat_key] = array('category_id' => $term->term_id, 'category_name' => $term->name, 'quantity' => 0, 'items_total' => 0); }
                    $job['sales_categories'][$cat_key]['quantity'] += $qty;
                    $job['sales_categories'][$cat_key]['items_total'] += $line_total;
                }
            }
        }
        $discount = max(0, $subtotal - $items_total);
        $shipping = (float) $order->get_shipping_total();
        $tax = (float) $order->get_total_tax();
        $total = (float) $order->get_total();
        $refund = abs((float) $order->get_total_refunded());
        $job['sales_agg'][$date]['refund_total'] += $refund;
        if ($revenue_eligible) {
            $job['sales_agg'][$date]['items_subtotal'] += $subtotal;
            $job['sales_agg'][$date]['items_total'] += $items_total;
            $job['sales_agg'][$date]['discount_total'] += $discount;
            $job['sales_agg'][$date]['shipping_total'] += $shipping;
            $job['sales_agg'][$date]['tax_total'] += $tax;
            $job['sales_agg'][$date]['order_total'] += $total;
            $job['sales_agg'][$date]['net_received'] += ($total - $refund);
        }
        if ($revenue_eligible) {
            $source = $order->get_meta('_eacm_utm_source', true);
            $medium = $order->get_meta('_eacm_utm_medium', true);
            $referrer = $order->get_meta('_eacm_referrer_host', true);
            // Continue reading order attribution metadata saved by earlier releases.
            if (!$source) { $source = $order->get_meta('_epc_utm_source', true); }
            if (!$medium) { $medium = $order->get_meta('_epc_utm_medium', true); }
            if (!$referrer) { $referrer = $order->get_meta('_epc_referrer_host', true); }
            if (!$source) {
                if (stripos($referrer, 'google.') !== false) { $source = 'google'; $medium = 'organic'; }
                elseif (!$referrer) { $source = 'direct'; $medium = 'none'; }
                else { $source = $referrer; $medium = 'referral'; }
            }
            $channel_key = strtolower($source . '|' . $medium);
            if (!isset($job['sales_channels'][$channel_key])) { $job['sales_channels'][$channel_key] = array('source' => $source, 'medium' => $medium, 'orders' => 0, 'revenue' => 0, 'refunds' => 0); }
            $job['sales_channels'][$channel_key]['orders']++;
            $job['sales_channels'][$channel_key]['revenue'] += $total;
            $job['sales_channels'][$channel_key]['refunds'] += $refund;
        }
    }

    private function write_sales_files(&$job) {
        $written = array();
        $written[] = $this->write_csv($job['dir'] . '/orders_daily.csv', array('date','orders','paid_orders','refunded_orders','cancelled_orders','failed_orders','items_subtotal','items_total','discount_total','shipping_total','tax_total','order_total','refund_total','net_received'), array_values($job['sales_agg']), true);
        $written[] = $this->write_csv($job['dir'] . '/product_sales.csv', array('product_id','variation_id','sku','product_name','quantity','items_subtotal','items_total','discount','refunded_items'), array_values($job['sales_products']), true);
        $written[] = $this->write_csv($job['dir'] . '/category_sales.csv', array('category_id','category_name','quantity','items_total'), array_values($job['sales_categories']), true);
        $written[] = $this->write_csv($job['dir'] . '/sales_channels.csv', array('source','medium','orders','revenue','refunds'), array_values($job['sales_channels']), true);
        return !in_array(false, $written, true);
    }

    private function process_events(&$job) {
        global $wpdb;
        $table = $wpdb->prefix . 'eacm_events';
        $daily = $wpdb->get_results($wpdb->prepare("SELECT event_date AS date, event_type, COUNT(*) AS event_count FROM %i WHERE event_date BETWEEN %s AND %s GROUP BY event_date,event_type ORDER BY event_date,event_type", $table, $job['from'], $job['to']), ARRAY_A);
        $pages = $wpdb->get_results($wpdb->prepare("SELECT event_type,page_path,product_id,COUNT(*) AS event_count FROM %i WHERE event_date BETWEEN %s AND %s GROUP BY event_type,page_path,product_id ORDER BY event_count DESC", $table, $job['from'], $job['to']), ARRAY_A);
        $daily_written = $this->write_csv($job['dir'] . '/site_events_daily.csv', array('date','event_type','event_count'), is_array($daily) ? $daily : array(), true);
        $pages_written = $this->write_csv($job['dir'] . '/site_events_pages.csv', array('event_type','page_path','product_id','event_count'), is_array($pages) ? $pages : array(), true);
        if (!$daily_written || !$pages_written) { return new WP_Error('eacm_events_write', 'نوشتن فایل‌های رویداد ناموفق بود.'); }
        $job['files']['site_events_daily.csv'] = is_array($daily) ? count($daily) : 0;
        $job['files']['site_events_pages.csv'] = is_array($pages) ? count($pages) : 0;
        $job['sources']['site_events'] = 'success';
        return true;
    }

    private function headers() {
        return array(
            'ga4_daily.csv' => array('date','sessions','activeUsers','newUsers','screenPageViews','engagedSessions','engagementRate','bounceRate','keyEvents','eventCount','averageSessionDuration'),
            'ga4_channels.csv' => array('sessionDefaultChannelGroup','sessions','activeUsers','engagedSessions','engagementRate','keyEvents','totalRevenue'),
            'ga4_sources.csv' => array('sessionSourceMedium','sessions','activeUsers','engagedSessions','engagementRate','keyEvents','totalRevenue'),
            'ga4_landing_pages.csv' => array('landingPage','sessions','activeUsers','engagementRate','keyEvents'),
            'ga4_pages.csv' => array('pagePath','pageTitle','screenPageViews','activeUsers','keyEvents'),
            'ga4_events.csv' => array('eventName','eventCount','keyEvents','eventValue'),
            'ga4_devices.csv' => array('deviceCategory','sessions','activeUsers','engagementRate','keyEvents'),
            'ga4_countries.csv' => array('country','sessions','activeUsers','engagementRate','keyEvents'),
            'gsc_daily.csv' => array('date','clicks','impressions','ctr','position'),
            'gsc_queries.csv' => array('query','clicks','impressions','ctr','position'),
            'gsc_pages.csv' => array('page','clicks','impressions','ctr','position'),
            'gsc_query_pages.csv' => array('query','page','clicks','impressions','ctr','position'),
            'gsc_devices.csv' => array('device','clicks','impressions','ctr','position'),
            'gsc_countries.csv' => array('country','clicks','impressions','ctr','position'),
            'orders_daily.csv' => array('date','orders','paid_orders','refunded_orders','cancelled_orders','failed_orders','items_subtotal','items_total','discount_total','shipping_total','tax_total','order_total','refund_total','net_received'),
            'product_sales.csv' => array('product_id','variation_id','sku','product_name','quantity','items_subtotal','items_total','discount','refunded_items'),
            'category_sales.csv' => array('category_id','category_name','quantity','items_total'),
            'sales_channels.csv' => array('source','medium','orders','revenue','refunds'),
            'site_events_daily.csv' => array('date','event_type','event_count'),
            'site_events_pages.csv' => array('event_type','page_path','product_id','event_count'),
        );
    }

    private function append_rows($path, $rows, $dimensions = array(), $metrics = array()) {
        $headers = array_merge($dimensions, $metrics);
        if (!file_exists($path) && !$this->write_csv($path, $headers, array(), true)) { return false; }
        if (!$rows) { return true; }
        // filesystem() guarantees the Direct method, so a real append is safe and avoids re-reading large files.
        if (!$this->filesystem()) { return false; }
        $append = $this->csv_to_string($headers, $rows, false);
        if (false === $append) { return false; }
        return false !== file_put_contents($path, $append, FILE_APPEND | LOCK_EX);
    }

    private function write_csv($path, $headers, $rows, $overwrite = false) {
        if (!$overwrite && file_exists($path)) {
            return $this->append_rows($path, $rows, $headers, array());
        }
        $contents = $this->csv_to_string($headers, $rows, true);
        if (false === $contents) { return false; }
        return $this->write_file($path, $contents);
    }

    private function csv_cell($value) {
        if (is_array($value) || is_object($value)) { $value = wp_json_encode($value, JSON_UNESCAPED_UNICODE); }
        $value = (string) $value;
        if ($value !== '' && preg_match('/^[=+@\-\t\r]/', $value)) { $value = "'" . $value; }
        return $value;
    }

    private function write_json($path, $data) {
        $json = wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        return false !== $json && $this->write_file($path, $json);
    }

    private function finalize(&$job) {
        $filesystem = $this->filesystem();
        if (!$filesystem) { return new WP_Error('eacm_filesystem_unavailable', 'فایل‌سیستم گزارش در دسترس نیست.'); }
        if (!is_dir($job['dir'] . '/summary') && !$filesystem->mkdir($job['dir'] . '/summary', FS_CHMOD_DIR)) { return new WP_Error('eacm_report_directory', 'ساخت پوشه summary ناموفق بود.'); }
        if (!is_dir($job['dir'] . '/schemas') && !$filesystem->mkdir($job['dir'] . '/schemas', FS_CHMOD_DIR)) { return new WP_Error('eacm_report_directory', 'ساخت پوشه schemas ناموفق بود.'); }
        $overview = array(
            'project' => get_bloginfo('name'), 'site_url' => home_url('/'), 'plugin_version' => EACM_VERSION, 'schema_version' => '1.0',
            'report_period' => array('from' => $job['from'], 'to_requested' => $job['to'], 'timezone' => isset($job['timezone']) ? $job['timezone'] : wp_timezone_string(), 'days_requested' => $job['days']),
            'generated_at' => current_time('mysql'), 'sources' => $job['sources'], 'file_rows' => $job['files'],
            'errors_count' => $job['error_count'], 'notes' => $job['notes'],
            'index_summary' => isset($job['index_summary']) ? $job['index_summary'] : null,
        );
        if (!$this->write_json($job['dir'] . '/summary/overview.json', $overview)) { return new WP_Error('eacm_report_write', 'نوشتن فایل خلاصه گزارش ناموفق بود.'); }
        $key_metrics = array(
            'period' => array('from' => $job['from'], 'to_requested' => $job['to']),
            'gsc_clicks_sum_daily' => $this->sum_csv_column($job['dir'] . '/gsc_daily.csv', 'clicks'),
            'gsc_impressions_sum_daily' => $this->sum_csv_column($job['dir'] . '/gsc_daily.csv', 'impressions'),
            'ga4_sessions_sum_daily' => $this->sum_csv_column($job['dir'] . '/ga4_daily.csv', 'sessions'),
            'ga4_page_views_sum_daily' => $this->sum_csv_column($job['dir'] . '/ga4_daily.csv', 'screenPageViews'),
            'woocommerce_paid_orders' => $this->sum_csv_column($job['dir'] . '/orders_daily.csv', 'paid_orders'),
            'woocommerce_net_received_sum' => $this->sum_csv_column($job['dir'] . '/orders_daily.csv', 'net_received'),
            'notes' => array('activeUsers is not summed into a period-unique user count; daily unique-user values overlap.', 'CTR and average position must be calculated from raw totals/weighted impressions, not by taking a simple average of daily values.')
        );
        if (!$this->write_json($job['dir'] . '/summary/key_metrics.json', $key_metrics)) { return new WP_Error('eacm_report_write', 'نوشتن شاخص‌های کلیدی گزارش ناموفق بود.'); }
        $coverage = array(
            'ga4_daily' => $this->date_coverage($job['dir'] . '/ga4_daily.csv'),
            'gsc_daily' => $this->date_coverage($job['dir'] . '/gsc_daily.csv'),
            'woocommerce_daily' => $this->date_coverage($job['dir'] . '/orders_daily.csv'),
        );
        $included_sections = array('seo', 'traffic', 'site_events', 'indexing', 'rich_results', 'https', 'sitemaps');
        if (isset($job['sources']['core_web_vitals']) && $job['sources']['core_web_vitals'] === 'success') { $included_sections[] = 'core_web_vitals'; }
        if (isset($job['sources']['woocommerce']) && $job['sources']['woocommerce'] !== 'not_installed') { $included_sections[] = 'sales'; }
        if (!$this->write_json($job['dir'] . '/manifest.json', array('name' => get_bloginfo('name') . ' – Site Analytics Report', 'schema_version' => '1.0', 'plugin_version' => EACM_VERSION, 'period' => $overview['report_period'], 'generated_at' => $overview['generated_at'], 'included_sections' => $included_sections, 'sources' => $job['sources'], 'coverage' => $coverage, 'files' => $job['files'], 'notes' => $job['notes']))) { return new WP_Error('eacm_report_write', 'نوشتن manifest گزارش ناموفق بود.'); }
        if (!$this->write_json($job['dir'] . '/data_quality.json', array(
            'status' => ($job['error_count'] || !empty($job['notes']) || count(array_filter($job['sources'], function($v){ return $v !== 'success' && $v !== 'not_installed'; })) > 0) ? 'partial' : 'completed',
            'sources' => $job['sources'],
            'coverage' => $coverage,
            'notes' => $job['notes'],
            'important_rules' => array(
                'GA4 and Search Console measure different things; sessions and clicks are not expected to match exactly.',
                'Search Console rows are aggregated and may omit anonymized/low-volume queries.',
                'GA4 uses only authorized Property data and may be affected by consent, tagging, filters, or thresholds.',
                'WooCommerce revenue includes processing/completed and fully refunded orders; cancelled/failed/pending orders are excluded from sales amounts.',
                'form_submit_attempt is only a submission attempt, not proof of successful form delivery.',
                'Blank or missing values mean unavailable/not returned, not numeric zero.'
            )
        ))) { return new WP_Error('eacm_report_write', 'نوشتن فایل کیفیت داده گزارش ناموفق بود.'); }
        $summary_files_written = array(
            $this->write_json($job['dir'] . '/schemas/data_dictionary.json', $this->data_dictionary()),
            $this->write_text($job['dir'] . '/summary/executive_summary.md', $this->summary_markdown($overview)),
            $this->write_text($job['dir'] . '/README_FA.md', $this->readme_markdown($overview)),
            $this->write_text($job['dir'] . '/AI_ANALYSIS_GUIDE.md', $this->ai_guide()),
        );
        if (in_array(false, $summary_files_written, true)) { return new WP_Error('eacm_report_write', 'نوشتن یکی از فایل‌های تکمیلی گزارش ناموفق بود.'); }
        $zip_path = $job['dir'] . '/Site_Analytics_Report_' . $job['days'] . 'D_' . str_replace('-', '', $job['to']) . '.zip';
        $file_paths = array();
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($job['dir'], FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getPathname() !== $zip_path) { $file_paths[] = $file->getPathname(); }
        }
        $zip = new ZipArchive();
        $open = $zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if (true !== $open) { return new WP_Error('eacm_zip_open', 'ساخت فایل ZIP ناموفق بود.'); }
        foreach ($file_paths as $path) {
            if (in_array(basename($path), array('.htaccess', 'index.php'), true)) { continue; }
            $relative = substr($path, strlen($job['dir']) + 1);
            if (!$zip->addFile($path, 'Site_Analytics_Report/' . str_replace(DIRECTORY_SEPARATOR, '/', $relative))) {
                $zip->close();
                return new WP_Error('eacm_zip_add_file', 'افزودن یکی از فایل‌های گزارش به ZIP ناموفق بود.');
            }
        }
        if (!$zip->close() || !file_exists($zip_path)) {
            return new WP_Error('eacm_zip_missing', 'فایل ZIP نهایی ساخته نشد.');
        }
        $job['zip_path'] = $zip_path;
        $job['message'] = 'گزارش آماده دانلود است.';
        return true;
    }

    private function sum_csv_column($path, $column) {
        if (!file_exists($path)) { return null; }
        $fp = fopen($path, 'rb'); if (!$fp) { return null; }
        $headers = fgetcsv($fp, 0, ',', '"', '\\'); if (!$headers) { fclose($fp); return null; }
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
        $index = array_search($column, $headers, true);
        if ($index === false) { fclose($fp); return null; }
        $sum = 0; $seen = false;
        while (($row = fgetcsv($fp, 0, ',', '"', '\\')) !== false) { if (isset($row[$index]) && is_numeric($row[$index])) { $sum += (float) $row[$index]; $seen = true; } }
        fclose($fp); return $seen ? $sum : null;
    }

    private function date_coverage($path) {
        if (!file_exists($path)) { return array('from' => null, 'to' => null, 'rows' => 0); }
        $fp = fopen($path, 'rb'); if (!$fp) { return array('from' => null, 'to' => null, 'rows' => 0); }
        $headers = fgetcsv($fp, 0, ',', '"', '\\'); if (!$headers) { fclose($fp); return array('from' => null, 'to' => null, 'rows' => 0); }
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
        $index = array_search('date', $headers, true); if ($index === false) { fclose($fp); return array('from' => null, 'to' => null, 'rows' => 0); }
        $min = null; $max = null; $count = 0;
        while (($row = fgetcsv($fp, 0, ',', '"', '\\')) !== false) {
            if (empty($row[$index]) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $row[$index])) { continue; }
            $date = $row[$index]; $min = $min === null || $date < $min ? $date : $min; $max = $max === null || $date > $max ? $date : $max; $count++;
        }
        fclose($fp); return array('from' => $min, 'to' => $max, 'rows' => $count);
    }

    private function write_text($path, $text) { return $this->write_file($path, $text); }

    private function summary_markdown($o) {
        $lines = array('# خلاصه مدیریتی گزارش سایت', '', '- بازه: ' . $o['report_period']['from'] . ' تا ' . $o['report_period']['to_requested'], '- منطقه زمانی: ' . $o['report_period']['timezone'], '- نسخه افزونه: ' . EACM_VERSION, '', '## وضعیت منابع');
        foreach ($o['sources'] as $k => $v) { $lines[] = '- ' . $k . ': ' . $v; }
        $lines[] = ''; $lines[] = '## تعداد ردیف فایل‌ها';
        foreach ($o['file_rows'] as $k => $v) { $lines[] = '- ' . $k . ': ' . $v; }
        if ($o['notes']) { $lines[] = ''; $lines[] = '## یادداشت‌ها و محدودیت‌ها'; foreach ($o['notes'] as $note) { $lines[] = '- ' . $note; } }
        $lines[] = ''; $lines[] = 'این فایل خلاصه وضعیت دریافت داده است، نه تحلیل قطعی عملکرد کسب‌وکار.';
        return implode("\n", $lines);
    }

    private function readme_markdown($o) {
        return "# گزارش سایت برای تحلیل در ChatGPT\n\n" .
            "بازه درخواستی: **{$o['report_period']['from']} تا {$o['report_period']['to_requested']}** ({$o['report_period']['timezone']}).\n\n" .
            "## بخش‌ها\n- SEO: داده‌های Search Console\n- Traffic: داده‌های GA4 و رویدادهای ثبت‌شده توسط افزونه\n- Sales: داده‌های فروش WooCommerce، در صورت فعال بودن آن\n- Site: رویدادهای ثبت‌شده توسط افزونه\n\n" .
            "## نکات مهم\n- نبودن ردیف به معنی صفر قطعی نیست.\n- GA4 Sessions با Search Console Clicks معیار یکسانی نیستند.\n- داده‌های Query سرچ کنسول ممکن است به دلیل محدودیت و ناشناس‌سازی کامل نباشند.\n- فروش خالص دریافتی در فایل سفارش‌ها به شکل total منهای refund ثبت شده و شامل هزینه ارسال و مالیات سفارش است.\n- اطلاعات شخصی مشتریان در فایل‌های خروجی قرار نمی‌گیرد.\n\n" .
            "## وضعیت منابع\n" . wp_json_encode($o['sources'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    }

    private function ai_guide() {
        return "# راهنمای تحلیل هوش مصنوعی\n\n" .
            "1. ابتدا manifest.json و data_quality.json را بخوان.\n" .
            "2. وضعیت اتصال هر منبع را کنترل کن و برای منبع فاقد داده، عدد صفر نساز.\n" .
            "3. در SEO از gsc_daily.csv برای روند کلی و از gsc_queries.csv و gsc_pages.csv برای تحلیل جزئی استفاده کن.\n" .
            "4. Search Console به صورت تجمیعی داده می‌دهد؛ مجموع Queryها ممکن است برابر آمار کلی نباشد.\n" .
            "5. در Traffic از ga4_daily.csv برای روند و ga4_channels.csv و ga4_sources.csv برای کانال‌ها استفاده کن.\n" .
            "6. تفاوت کلیک، نشست و کاربر را حفظ کن؛ GA4 و Search Console را به‌صورت یک‌به‌یک برابر ندان.\n" .
            "7. اگر WooCommerce نصب باشد، در Sales فقط سفارش‌های processing/completed به عنوان سفارش پرداخت‌شده محاسبه شده‌اند. مبلغ سفارش شامل ارسال و مالیات است؛ فایل product_sales فروش اقلام را جدا می‌کند.\n" .
            "8. در صورت فعال بودن WooCommerce، UTM و منبع سفارش فقط برای سفارش‌هایی موجود است که بعد از نصب افزونه و ثبت کوکی انتساب ایجاد شده‌اند؛ برای سفارش‌های قدیمی ممکن است خالی باشد.\n" .
            "9. site_events_daily.csv رویدادهای محلی افزونه را دارد؛ form_submit_attempt فقط تلاش ارسال فرم است و اثبات ارسال موفق فرم نیست.\n" .
            "10. وضعیت ایندکس: index_status_summary.csv همان دسته‌بندی گزارش Pages سرچ کنسول است (404، Crawled - currently not indexed، Discovered - currently not indexed، Duplicate، noindex و ...). این آمار از بررسی تک‌تک URLها ساخته شده و فقط URLهای بررسی‌شده را پوشش می‌دهد؛ مقدار never_inspected در overview.json را بخوان و نتیجه را به کل سایت تعمیم قطعی نده. نمونه URL هر وضعیت در ستون sample_urls و فهرست کامل در index_status_urls.csv است.\n" .
            "11. ریچ‌ریزالت‌ها (Product snippets و ...) در rich_results_summary.csv است و فقط URLهای بررسی‌شده را شامل می‌شود. Core Web Vitals در core_web_vitals.csv از داده واقعی کاربران (CrUX) است؛ نبود داده یعنی ترافیک کم، نه خوب یا بد بودن. HTTPS در https_status.csv و سایت‌مپ‌ها در gsc_sitemaps.csv است. gsc_search_appearance.csv و gsc_search_types_daily.csv نمایش‌های ویژه و انواع جست‌وجو (web/image/video/news/discover) را جدا می‌کنند.\n" .
            "12. خروجی را با تفکیک نقاط قوت، ضعف، ریسک داده، فرصت‌های سریع و برنامه اجرایی 30/60/90 روزه ارائه کن.\n";
    }

    private function data_dictionary() {
        return array(
            'index_status_urls.csv' => array('verdict'=>'PASS یعنی ایندکس‌شده؛ NEUTRAL یعنی حذف‌شده/ایندکس‌نشده عمدی (مثل noindex یا canonical دیگر)؛ FAIL یعنی خطا','coverage_state'=>'همان وضعیت گزارش Pages سرچ کنسول (مثل Crawled - currently not indexed، Not found (404))','page_fetch_state'=>'نتیجه دریافت صفحه توسط گوگل','robots_txt_state'=>'وضعیت robots.txt','google_canonical'=>'canonical انتخابی گوگل','user_canonical'=>'canonical اعلام‌شده در صفحه','in_sitemap'=>'1 یعنی URL در سایت‌مپ بوده','rich_errors'=>'تعداد خطاهای ریچ‌ریزالت','rich_warnings'=>'تعداد هشدارهای ریچ‌ریزالت'),
            'index_status_summary.csv' => array('count'=>'تعداد URL بررسی‌شده در این وضعیت','percent'=>'درصد از URLهای بررسی‌شده'),
            'rich_results_summary.csv' => array('rich_type'=>'نوع ریچ‌ریزالت مثل Product snippets یا Merchant listings','issue_items'=>'تعداد آیتم‌های دارای این مشکل'),
            'core_web_vitals.csv' => array('LCP_p75_ms'=>'صدک ۷۵ بزرگ‌ترین نمایش محتوا (خوب ≤ 2500)','INP_p75_ms'=>'صدک ۷۵ تعامل تا نمایش بعدی (خوب ≤ 200)','CLS_p75'=>'صدک ۷۵ جابه‌جایی چیدمان (خوب ≤ 0.1)','cwv_status'=>'وضعیت کلی؛ فقط اگر LCP، INP و CLS هر سه خوب باشند good است'),
            'gsc_daily.csv' => array('date'=>'تاریخ روز','clicks'=>'کلیک گوگل','impressions'=>'نمایش در نتایج','ctr'=>'نرخ کلیک به صورت اعشاری','position'=>'میانگین رتبه؛ عدد کمتر بهتر است'),
            'ga4_daily.csv' => array('date'=>'تاریخ','sessions'=>'نشست','activeUsers'=>'کاربر فعال','newUsers'=>'کاربر جدید','screenPageViews'=>'بازدید صفحه','engagedSessions'=>'نشست درگیر','engagementRate'=>'نرخ تعامل اعشاری','bounceRate'=>'نرخ پرش اعشاری','keyEvents'=>'رویدادهای کلیدی','eventCount'=>'تعداد رویداد','averageSessionDuration'=>'میانگین مدت نشست بر حسب ثانیه'),
            'orders_daily.csv' => array('orders'=>'کل سفارش‌های ایجادشده','paid_orders'=>'سفارش‌های processing/completed','refunded_orders'=>'سفارش‌های کاملاً بازپرداخت‌شده','items_subtotal'=>'جمع قیمت اقلام پیش از تخفیف','items_total'=>'جمع اقلام پس از تخفیف؛ بدون ارسال/مالیات','discount_total'=>'تخفیف اقلام','shipping_total'=>'هزینه ارسال','tax_total'=>'مالیات','order_total'=>'کل مبلغ سفارش','refund_total'=>'کل بازپرداخت','net_received'=>'مجموع کل سفارش منهای بازپرداخت برای سفارش‌های پرداخت‌شده'),
        );
    }

    public function ajax_download() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        $job_id = isset($_GET['job_id']) && is_scalar($_GET['job_id']) ? sanitize_text_field(wp_unslash($_GET['job_id'])) : '';
        if (!preg_match('/^eacm_[0-9]+_[a-z0-9]{12}$/', $job_id)) { wp_die('شناسه گزارش معتبر نیست.', 400); }
        check_admin_referer('eacm_download_' . $job_id);
        $job = get_transient('eacm_export_' . $job_id);
        if (!is_array($job) || !isset($job['user_id']) || (int) $job['user_id'] !== get_current_user_id()) {
            wp_die('فایل گزارش در دسترس نیست یا منقضی شده است.', 404);
        }
        $uploads = wp_upload_dir();
        $base_directory = isset($uploads['basedir']) ? realpath($uploads['basedir']) : false;
        $job_directory = !empty($job['dir']) && is_string($job['dir']) ? realpath($job['dir']) : false;
        $zip_path = !empty($job['zip_path']) && is_string($job['zip_path']) ? realpath($job['zip_path']) : false;
        $valid_directory = $base_directory && $job_directory && 0 === strpos($job_directory, trailingslashit($base_directory)) && 0 === strpos(basename($job_directory), 'eacm-private-');
        $valid_zip = $valid_directory && $zip_path && 0 === strpos($zip_path, trailingslashit($job_directory)) && is_file($zip_path);
        if (!$valid_zip) {
            wp_die('فایل گزارش در دسترس نیست یا منقضی شده است.', 404);
        }

        nocache_headers();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name(basename($zip_path)) . '"');
        header('Content-Length: ' . filesize($zip_path));
        readfile($zip_path);
        wp_delete_file($zip_path);
        $this->remove_dir($job_directory);
        delete_transient('eacm_export_' . $job_id);
        exit;
    }

    public function ajax_cancel() {
        $this->check_ajax();
        $job_id = isset($_POST['job_id']) && is_scalar($_POST['job_id']) ? sanitize_text_field(wp_unslash($_POST['job_id'])) : '';
        $job = get_transient('eacm_export_' . $job_id);
        if ($job && is_array($job) && (int) $job['user_id'] === get_current_user_id()) {
            $this->remove_dir(isset($job['dir']) ? $job['dir'] : '');
            delete_transient('eacm_export_' . $job_id);
        }
        wp_send_json_success(array('message' => 'گزارش لغو شد.'));
    }

    private function remove_dir($directory) {
        if (!$directory || !is_dir($directory)) { return; }
        $uploads = wp_upload_dir();
        $base_directory = isset($uploads['basedir']) ? realpath($uploads['basedir']) : false;
        $real_directory = realpath($directory);
        if (!$base_directory || !$real_directory || 0 !== strpos($real_directory, trailingslashit($base_directory)) || 0 !== strpos(basename($real_directory), 'eacm-private-')) {
            return;
        }
        $filesystem = $this->filesystem();
        if ($filesystem) { $filesystem->delete($real_directory, true); }
    }

}
