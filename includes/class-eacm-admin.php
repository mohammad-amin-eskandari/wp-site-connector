<?php
if (!defined('ABSPATH')) { exit; }

class EACM_Admin {
    private $google;
    private $exporter;
    private $index;

    public function __construct($google, $exporter, $index) {
        $this->google = $google; $this->exporter = $exporter; $this->index = $index;
        add_action('admin_menu', array($this, 'menu'));
        add_action('admin_enqueue_scripts', array($this, 'assets'));
        add_action('admin_post_eacm_save_settings', array($this, 'save_settings'));
        add_action('admin_post_eacm_google_connect', array($this, 'google_connect'));
        add_action('admin_post_eacm_google_callback', array($this, 'google_callback'));
        add_action('admin_post_eacm_google_disconnect', array($this, 'google_disconnect'));
        add_action('admin_post_eacm_google_test', array($this, 'google_test'));
        add_action('admin_post_eacm_mcp_rotate_token', array($this, 'mcp_rotate_token'));
    }

    private function post_value($key) {
        return isset($_POST[$key]) && is_scalar($_POST[$key]) ? (string) wp_unslash($_POST[$key]) : '';
    }

    public function menu() {
        add_options_page('Eskandari Analytics Connector for MCP', 'Eskandari Analytics', 'manage_options', EACM_ADMIN_PAGE, array($this, 'render'));
    }

    public function assets($hook) {
        if ($hook !== 'settings_page_' . EACM_ADMIN_PAGE) { return; }
        wp_enqueue_style('eacm-admin', EACM_URL . 'assets/admin.css', array(), EACM_VERSION);
        wp_enqueue_script('eacm-admin', EACM_URL . 'assets/admin.js', array(), EACM_VERSION, true);
        wp_localize_script('eacm-admin', 'EACM_ADMIN', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('eacm_export_nonce'),
            'indexNonce' => wp_create_nonce('eacm_index_nonce'),
            'strings' => array('starting' => 'در حال آماده‌سازی...', 'working' => 'در حال دریافت اطلاعات...', 'done' => 'گزارش آماده شد.', 'failed' => 'ساخت گزارش ناموفق بود.'),
        ));
    }

    public function save_settings() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        check_admin_referer('eacm_save_settings');
        $s = EACM_Security::settings();
        $s['google_client_id'] = sanitize_text_field($this->post_value('google_client_id'));
        $s['ga4_property_id'] = preg_replace('/[^0-9]/', '', sanitize_text_field($this->post_value('ga4_property_id')));
        $gsc_raw = trim(sanitize_text_field($this->post_value('gsc_site_url')));
        // Domain properties use the sc-domain: prefix, which esc_url_raw() would strip.
        if (stripos($gsc_raw, 'sc-domain:') === 0) {
            $domain = strtolower(preg_replace('/[^A-Za-z0-9.\-]/', '', substr($gsc_raw, 10)));
            $gsc = $domain !== '' ? 'sc-domain:' . $domain : '';
        } else {
            $gsc = trim(esc_url_raw($gsc_raw));
        }
        $s['gsc_site_url'] = $gsc;
        foreach (array('google_client_secret' => 'google_client_secret_enc', 'google_api_key' => 'google_api_key_enc') as $input => $store) {
            $value = $this->post_value($input);
            if ($value !== '') {
                $encrypted = EACM_Security::encrypt($value);
                if (is_wp_error($encrypted)) { EACM_Security::redirect_notice($encrypted->get_error_message(), 'error'); }
                $s[$store] = $encrypted;
            }
        }
        $s['track_events'] = '1' === $this->post_value('track_events') ? '1' : '';
        $s['track_attribution'] = '1' === $this->post_value('track_attribution') ? '1' : '';
        $s['selector_inquiry'] = sanitize_text_field($this->post_value('selector_inquiry'));
        $s['selector_call'] = sanitize_text_field($this->post_value('selector_call'));
        $s['selector_whatsapp'] = sanitize_text_field($this->post_value('selector_whatsapp'));
        $s['selector_joinchat'] = sanitize_text_field($this->post_value('selector_joinchat'));
        $s['selector_form'] = sanitize_text_field($this->post_value('selector_form'));
        $s['mcp_enabled'] = '1' === $this->post_value('mcp_enabled') ? 1 : 0;
        $s['mcp_write_enabled'] = '1' === $this->post_value('mcp_write_enabled') ? 1 : 0;
        $s['mcp_private_read'] = '1' === $this->post_value('mcp_private_read') ? 1 : 0;
        $raw_origins = sanitize_textarea_field($this->post_value('mcp_allowed_origins'));
        $origin_lines = preg_split('/\r\n|\r|\n/', $raw_origins);
        $clean_origins = array();
        foreach ($origin_lines as $origin) {
            $origin = trim($origin);
            if ($origin === '') { continue; }
            $parts = wp_parse_url($origin);
            if (!$parts || empty($parts['scheme']) || empty($parts['host']) || !in_array(strtolower($parts['scheme']), array('http','https'), true) || !empty($parts['path']) || !empty($parts['query']) || !empty($parts['fragment'])) { continue; }
            $normalized = strtolower($parts['scheme']) . '://' . strtolower($parts['host']);
            if (!empty($parts['port'])) { $normalized .= ':' . (int) $parts['port']; }
            $clean_origins[] = $normalized;
        }
        $s['mcp_allowed_origins'] = implode("\n", array_unique($clean_origins));
        update_option(EACM_OPTION, $s, false);
        EACM_Security::log('settings', 'success', 'تنظیمات افزونه ذخیره شد.');
        EACM_Security::redirect_notice('تنظیمات با موفقیت ذخیره شد.');
    }

    public function google_connect() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        check_admin_referer('eacm_google_connect');
        $url = $this->google->connect_url();
        if (is_wp_error($url)) { EACM_Security::redirect_notice($url->get_error_message(), 'error'); }
        // The destination is a fixed Google OAuth endpoint generated by EACM_Google.
        wp_redirect(esc_url_raw($url), 302, 'Eskandari Analytics Connector for MCP'); exit;
    }

    public function google_callback() { $this->google->handle_callback(); }

    public function google_disconnect() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        check_admin_referer('eacm_google_disconnect');
        $this->google->disconnect();
        EACM_Security::log('google', 'warning', 'اتصال Google قطع شد.');
        EACM_Security::redirect_notice('اتصال گوگل قطع شد.');
    }

    public function google_test() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        check_admin_referer('eacm_google_test');
        $result = $this->google->test_connection();
        if (is_wp_error($result)) {
            EACM_Security::log('google', 'error', $result->get_error_message());
            EACM_Security::redirect_notice('آزمایش اتصال گوگل ناموفق بود: ' . $result->get_error_message(), 'error');
        }
        EACM_Security::log('google', 'success', 'اتصال GA4 و Search Console آزمایش شد.');
        $hint = !empty($result['property_hint']) ? ' ' . $result['property_hint'] : '';
        EACM_Security::redirect_notice('اتصال گوگل موفق است. ردیف‌های آزمایشی GA4: ' . $result['ga4_rows'] . '؛ Search Console: ' . $result['gsc_rows'] . '.' . $hint, $hint ? 'error' : 'success');
    }

    public function mcp_rotate_token() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        check_admin_referer('eacm_mcp_rotate_token');
        try { $token = 'eacmmcp_' . bin2hex(random_bytes(32)); }
        catch (Exception $e) { EACM_Security::redirect_notice('تولید توکن امن ناموفق بود؛ وضعیت OpenSSL/منبع تصادفی هاست را بررسی کنید.', 'error'); }
        $s = EACM_Security::settings();
        $s['mcp_token_hash'] = hash('sha256', $token);
        $s['mcp_enabled'] = 1;
        update_option(EACM_OPTION, $s, false);
        set_transient('eacm_mcp_new_token_' . get_current_user_id(), $token, 15 * MINUTE_IN_SECONDS);
        EACM_Security::log('mcp', 'success', 'MCP bearer token generated/rotated by an administrator.');
        EACM_Security::redirect_notice('توکن MCP ساخته شد. آن را همین حالا کپی و در جای امن ذخیره کنید؛ فقط یک بار نمایش داده می‌شود.');
    }


    private function render_index_panel() {
        $sum = $this->index->summary(5);
        $q = $sum['queue'];
        ?>
            <div class="eacm-panel eacm-index-panel">
                <h2>۶. وضعیت ایندکس، ریچ‌ریزالت، HTTPS و Core Web Vitals</h2>
                <p class="description">API رسمی سرچ کنسول گزارش‌های «Pages / Core Web Vitals / HTTPS / Rich results» را مستقیم نمی‌دهد. این بخش همان آمار را با بررسی تک‌تک URLها (URL Inspection API)، سایت‌مپ‌ها و Chrome UX Report بازسازی می‌کند. نتایج در پایگاه داده سایت ذخیره می‌شود تا سقف روزانه گوگل (حدود ۲۰۰۰ بررسی) مشکلی ایجاد نکند.</p>
                <div class="eacm-status-grid">
                    <div class="eacm-status-card"><span>URL در فهرست</span><strong><?php echo esc_html(number_format_i18n($q['total_urls'])); ?></strong><small>سایت‌مپ + سرچ کنسول + محتوای وردپرس</small></div>
                    <div class="eacm-status-card"><span>بررسی‌شده</span><strong><?php echo esc_html(number_format_i18n($q['inspected_ok'])); ?></strong><small>بررسی‌نشده: <?php echo esc_html(number_format_i18n($q['never_inspected'])); ?> · خطا: <?php echo esc_html(number_format_i18n($q['inspection_failed'])); ?></small></div>
                    <div class="eacm-status-card"><span>سهمیه امروز</span><strong><?php echo esc_html(number_format_i18n($q['quota_used_today'])); ?> / ۲٬۰۰۰</strong><small>ریست روزانه به وقت پاسیفیک</small></div>
                </div>
                <div class="eacm-actions">
                    <button type="button" class="button button-primary" id="eacm-index-sync">۱) همگام‌سازی فهرست URL</button>
                    <button type="button" class="button button-primary" id="eacm-index-run">۲) شروع / ادامه بررسی ایندکس</button>
                    <button type="button" class="button" id="eacm-index-stop" hidden>توقف</button>
                    <button type="button" class="button button-link-delete" id="eacm-index-reset">پاک‌کردن نتایج</button>
                </div>
                <p id="eacm-index-message" class="description" aria-live="polite"></p>

                <?php if (!empty($sum['by_coverage_state'])) : ?>
                <h3>خلاصه وضعیت ایندکس (<?php echo esc_html($sum['indexed_vs_not']['indexed_percent']); ?>٪ ایندکس‌شده)</h3>
                <table class="widefat striped eacm-log-table"><thead><tr><th>وضعیت</th><th>تعداد</th><th>درصد</th><th>نمونه URL</th></tr></thead><tbody>
                <?php foreach ($sum['by_coverage_state'] as $row) : ?>
                    <tr><td><strong><?php echo esc_html($row['label_fa']); ?></strong><br><small dir="ltr"><?php echo esc_html($row['coverage_state']); ?> · <?php echo esc_html($row['verdict']); ?></small></td><td><?php echo esc_html(number_format_i18n($row['count'])); ?></td><td><?php echo esc_html($row['percent']); ?>٪</td>
                    <td dir="ltr"><?php foreach ((array) $row['sample_urls'] as $u) : ?><a href="<?php echo esc_url($u); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html(wp_parse_url($u, PHP_URL_PATH) ?: $u); ?></a><br><?php endforeach; ?></td></tr>
                <?php endforeach; ?>
                </tbody></table>
                <?php
                $rich = $sum['rich_results'];
                if (!empty($rich['types'])) : ?>
                <h3>ریچ‌ریزالت‌ها (Product snippets، Merchant listings، Breadcrumbs و ...)</h3>
                <table class="widefat striped eacm-log-table"><thead><tr><th>نوع</th><th>URL</th><th>آیتم معتبر</th><th>با خطا</th><th>با هشدار</th><th>رایج‌ترین مشکل</th></tr></thead><tbody>
                <?php foreach ($rich['types'] as $t) : ?>
                    <tr><td dir="ltr"><?php echo esc_html($t['type']); ?></td><td><?php echo esc_html(number_format_i18n($t['urls'])); ?></td><td><?php echo esc_html(number_format_i18n($t['valid_items'])); ?></td><td><?php echo esc_html(number_format_i18n($t['items_with_errors'])); ?></td><td><?php echo esc_html(number_format_i18n($t['items_with_warnings'])); ?></td><td dir="ltr"><?php echo !empty($t['issues'][0]) ? esc_html($t['issues'][0]['severity'] . ': ' . $t['issues'][0]['message'] . ' (' . $t['issues'][0]['items'] . ')') : '—'; ?></td></tr>
                <?php endforeach; ?>
                </tbody></table>
                <?php endif; ?>
                <?php endif; ?>

                <h3>گزارش‌های زنده</h3>
                <div class="eacm-actions">
                    <button type="button" class="button eacm-live" data-what="sitemaps">سایت‌مپ‌ها</button>
                    <button type="button" class="button eacm-live" data-what="https">HTTPS</button>
                    <button type="button" class="button eacm-live" data-what="cwv">Core Web Vitals</button>
                    <button type="button" class="button eacm-live" data-what="properties">بررسی Property</button>
                </div>
                <div id="eacm-live-output" class="eacm-live-output" dir="ltr"></div>
            </div>
        <?php
    }

    private function status_badge($ok, $yes = 'متصل', $no = 'متصل نیست') {
        return '<span class="eacm-badge ' . ($ok ? 'is-ok' : 'is-off') . '">' . esc_html($ok ? $yes : $no) . '</span>';
    }

    public function render() {
        if (!current_user_can('manage_options')) { return; }
        $s = EACM_Security::settings();
        $google_ok = $this->google->is_connected();
        $mcp_enabled = !empty($s['mcp_enabled']) && !empty($s['mcp_token_hash']);
        $mcp_token_new = get_transient('eacm_mcp_new_token_' . get_current_user_id());
        if ($mcp_token_new) { delete_transient('eacm_mcp_new_token_' . get_current_user_id()); }
        global $wpdb;
        $event_count = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $wpdb->prefix . 'eacm_events'));
        $logs = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY id DESC LIMIT %d', $wpdb->prefix . 'eacm_logs', 8), ARRAY_A);
        $notice_value = isset($_GET['eacm_notice']) && is_scalar($_GET['eacm_notice']) ? wp_unslash($_GET['eacm_notice']) : '';
        $notice_type_value = isset($_GET['eacm_notice_type']) && is_scalar($_GET['eacm_notice_type']) ? sanitize_key(wp_unslash($_GET['eacm_notice_type'])) : '';
        $notice = sanitize_text_field($notice_value);
        $notice_type = 'error' === $notice_type_value ? 'error' : 'success';
        $redirect = $this->google->redirect_uri();
        $mcp_endpoint = rest_url(EACM_REST_NS . '/mcp');
        ?>
        <div class="wrap eacm-wrap">
            <div class="eacm-header"><div><span class="eacm-kicker">ANALYTICS CONNECTOR · ANALYTICS + MCP</span><h1>اتصال و گزارش‌گیری سایت <small>نسخه <?php echo esc_html(EACM_VERSION); ?></small></h1><p>اتصال GA4، Search Console و ایجنت‌های هوش مصنوعی از طریق MCP امن</p></div><div class="eacm-header-mark">SC</div></div>
            <?php if ($notice) : ?><div class="notice notice-<?php echo esc_attr($notice_type); ?> is-dismissible"><p><?php echo esc_html($notice); ?></p></div><?php endif; ?>
            <div class="eacm-status-grid">
                <div class="eacm-status-card"><span>Google Analytics + Search Console</span><?php echo $this->status_badge($google_ok); ?><small>OAuth 2.0 · Read Only</small></div>
                <div class="eacm-status-card"><span>درگاه MCP</span><?php echo $this->status_badge($mcp_enabled); ?><small>اتصال ایجنت‌ها و ابزارهای هوش مصنوعی</small></div>
                <div class="eacm-status-card"><span>رویدادهای سایت</span><strong><?php echo esc_html(number_format_i18n($event_count)); ?></strong><small>تماس، استعلام و پیام‌رسان</small></div>
            </div>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="eacm-panel">
                <input type="hidden" name="action" value="eacm_save_settings">
                <?php wp_nonce_field('eacm_save_settings'); ?>
                <h2>۱. تنظیمات Google Analytics و Search Console</h2>
                <div class="eacm-section-title"><span>اتصال گوگل</span><?php echo $this->status_badge($google_ok); ?></div>
                <p class="description">این دو سرویس با یک مجوز OAuth فقط‌خواندنی متصل می‌شوند. Client Secret و توکن‌ها رمزنگاری می‌شوند.</p>
                <div class="eacm-form-grid">
                    <label><strong>Google OAuth Client ID</strong><input type="text" name="google_client_id" value="<?php echo esc_attr(isset($s['google_client_id']) ? $s['google_client_id'] : ''); ?>" placeholder="xxxx.apps.googleusercontent.com" dir="ltr"></label>
                    <label><strong>Google OAuth Client Secret</strong><input type="password" name="google_client_secret" value="" placeholder="<?php echo EACM_Security::secret('google_client_secret_enc') ? 'ذخیره شده؛ برای حفظ مقدار خالی بگذارید' : 'GOCSPX-...'; ?>" autocomplete="new-password" dir="ltr"><small>برای تغییر، مقدار جدید وارد کنید.</small></label>
                    <label><strong>GA4 Property ID</strong><input type="text" name="ga4_property_id" value="<?php echo esc_attr(isset($s['ga4_property_id']) ? $s['ga4_property_id'] : ''); ?>" dir="ltr"><small>شناسه عددی Property، نه Measurement ID.</small></label>
                    <label><strong>Search Console Property URL</strong><input type="url" name="gsc_site_url" value="<?php echo esc_attr(isset($s['gsc_site_url']) ? $s['gsc_site_url'] : home_url('/')); ?>" dir="ltr"><small>آدرس دقیق Property ثبت‌شده در سرچ کنسول. برای Domain property بنویسید: <code>sc-domain:example.com</code></small></label>
                    <label><strong>Google API Key (برای Core Web Vitals)</strong><input type="password" name="google_api_key" value="" placeholder="<?php echo EACM_Security::secret('google_api_key_enc') ? 'ذخیره شده؛ برای حفظ مقدار خالی بگذارید' : 'AIza...'; ?>" autocomplete="new-password" dir="ltr"><small>اختیاری. در Google Cloud باید «Chrome UX Report API» فعال باشد. بدون آن فقط بخش Core Web Vitals کار نمی‌کند.</small></label>
                </div>
                <div class="eacm-callback"><strong>Authorized redirect URI</strong><code><?php echo esc_html($redirect); ?></code><button type="button" class="button eacm-copy" data-copy="<?php echo esc_attr($redirect); ?>">کپی آدرس</button></div>
                <div class="eacm-check-grid eacm-google-actions">
                    <label>پس از ذخیره تنظیمات، از دکمه‌های اتصال و آزمایش گوگل در بخش بعدی استفاده کنید.</label>
                </div>

                <hr>
                <h2>۲. رهگیری رویدادها و انتساب ورودی</h2>
                <p class="description">این دو قابلیت به‌صورت پیش‌فرض خاموش هستند. برای اجرا، باید یک سامانه مدیریت رضایت سازگار با <a href="https://wordpress.org/plugins/wp-consent-api/" target="_blank" rel="noopener noreferrer">WP Consent API</a> فعال باشد، نوع رضایت سایت تعیین شده باشد و دسته «statistics» برای بازدیدکننده مجاز باشد. در نبود رضایت معتبر، کد رهگیری اجرا نمی‌شود.</p>
                <div class="eacm-check-grid">
                    <label><input type="checkbox" name="track_events" value="1" <?php checked(!empty($s['track_events'])); ?>> فعال‌سازی ثبت رویدادهای سایت (تماس، استعلام، واتساپ و فرم)</label>
                    <label><input type="checkbox" name="track_attribution" value="1" <?php checked(!empty($s['track_attribution'])); ?>> فعال‌سازی انتساب ورودی (UTM، مسیر ورود و دامنه ارجاع‌دهنده)</label>
                </div>

                <hr>
                <h2>۳. درگاه MCP برای هوش مصنوعی و ایجنت‌ها</h2>
                <p class="description">برای اتصال MCP، endpoint و توکن Bearer را به کلاینت بدهید. توکن را داخل URL نگذارید و فقط به ایجنت‌هایی بدهید که به آن‌ها اعتماد دارید.</p>
                <div class="eacm-check-grid">
                    <label><input type="checkbox" name="mcp_enabled" value="1" <?php checked(!empty($s['mcp_enabled'])); ?>> فعال‌بودن درگاه MCP</label>
                    <label><input type="checkbox" name="mcp_private_read" value="1" <?php checked(!empty($s['mcp_private_read'])); ?>> اجازه خواندن پیش‌نویس‌ها و محتوای خصوصی</label>
                    <label><input type="checkbox" name="mcp_write_enabled" value="1" <?php checked(!empty($s['mcp_write_enabled'])); ?>> فعال‌کردن ابزارهای نوشتن محتوا</label>
                </div>
                <label class="eacm-origin-field"><strong>Originهای مجاز (اختیاری؛ هر خط یک Origin کامل)</strong><textarea name="mcp_allowed_origins" rows="3" dir="ltr" placeholder="https://your-agent.example"><?php echo esc_textarea(isset($s['mcp_allowed_origins']) ? $s['mcp_allowed_origins'] : ''); ?></textarea><small>برای کلاینت‌های مرورگری فقط Origin دقیق را وارد کنید؛ ستاره (*) مجاز نیست. اتصال‌های سروربه‌سرور معمولاً نیازی به Origin ندارند.</small></label>
                <p class="submit"><button class="button button-primary button-hero">ذخیره تنظیمات</button></p>
            </form>

            <div class="eacm-panel eacm-mcp-panel">
                <h2>۴. آدرس MCP و توکن اتصال</h2>
                <div class="eacm-callback"><strong>MCP Endpoint</strong><code><?php echo esc_html($mcp_endpoint); ?></code><button type="button" class="button eacm-copy" data-copy="<?php echo esc_attr($mcp_endpoint); ?>">کپی آدرس</button></div>
                <p><strong>روش احراز هویت:</strong> <code>Authorization: Bearer YOUR_MCP_TOKEN</code></p>
                <?php if ($mcp_token_new) : ?>
                    <div class="notice notice-success inline"><p><strong>توکن جدید؛ همین حالا کپی کنید، پس از خروج از این صفحه دوباره نمایش داده نمی‌شود:</strong></p><code class="eacm-token-value"><?php echo esc_html($mcp_token_new); ?></code> <button type="button" class="button eacm-copy" data-copy="<?php echo esc_attr($mcp_token_new); ?>">کپی توکن</button></div>
                <?php endif; ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="eacm-mcp-token-form">
                    <input type="hidden" name="action" value="eacm_mcp_rotate_token"><?php wp_nonce_field('eacm_mcp_rotate_token'); ?>
                    <button class="button button-secondary"><?php echo !empty($s['mcp_token_hash']) ? 'ساخت/تعویض توکن MCP' : 'ساخت توکن MCP'; ?></button>
                    <span class="description">تعویض توکن، اتصال تمام کلاینت‌های استفاده‌کننده از توکن قبلی را قطع می‌کند.</span>
                </form>
                <p><strong>ابزارهای خواندنی:</strong> مشخصات پایهٔ سایت، جست‌وجو و خواندن محتوا، گزارش GA4، گزارش Search Console و رویدادهای ثبت‌شده. ابزارهای محصول و سفارش فقط در صورت فعال‌بودن WooCommerce در دسترس‌اند.</p>
                <p><strong>ابزارهای نوشتن (اختیاری):</strong> ساخت/ویرایش پیش‌نویس‌ها؛ در صورت فعال‌بودن WooCommerce، تغییر عنوان/توضیحات محصول نیز در دسترس است. قیمت، موجودی، سفارش‌ها، کاربران، افزونه‌ها، تنظیمات حساس و اجرای کد از طریق این درگاه تغییر نمی‌کنند.</p>
                <p class="description">این افزونه MCP Streamable HTTP را با JSON-RPC روی POST ارائه می‌کند. کلاینت باید از MCP remote endpoint و هدر Authorization/Bearer پشتیبانی کند.</p>
            </div>

            <div class="eacm-panel">
                <h2>۵. اتصال و آزمایش Google</h2>
                <div class="eacm-actions">
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="eacm_google_connect"><?php wp_nonce_field('eacm_google_connect'); ?>
                        <button class="button button-primary" <?php disabled(empty($s['google_client_id']) || !EACM_Security::secret('google_client_secret_enc')); ?>>اتصال / تأیید مجوز گوگل</button>
                    </form>
                    <?php if ($google_ok) : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="eacm_google_test"><?php wp_nonce_field('eacm_google_test'); ?><button class="button">آزمایش GA4 و Search Console</button></form>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="eacm_google_disconnect"><?php wp_nonce_field('eacm_google_disconnect'); ?><button class="button button-link-delete" onclick="return confirm('اتصال گوگل قطع شود؟')">قطع اتصال گوگل</button></form>
                    <?php endif; ?>
                </div>
            </div>

            <?php $this->render_index_panel(); ?>

            <div class="eacm-panel eacm-export-panel">
                <h2>۷. تهیه گزارش مخصوص ChatGPT</h2>
                <p>گزارش ZIP شامل CSV و JSON برای داده‌های GA4، Search Console و رویدادهای سایت ساخته می‌شود؛ در صورت فعال‌بودن WooCommerce، گزارش فروش نیز به آن اضافه می‌شود. اطلاعات شخصی مشتریان در خروجی قرار نمی‌گیرد.</p>
                <div class="eacm-export-controls"><label for="eacm-days"><strong>بازه گزارش</strong><select id="eacm-days"><option value="480">۴۸۰ روز (حدود ۱۶ ماه، حداکثر داده سرچ کنسول)</option><option value="365" selected>۳۶۵ روز کامل اخیر (تا دیروز)</option><option value="90">۹۰ روز</option><option value="30">۳۰ روز</option><option value="7">۷ روز</option></select></label><label for="eacm-inspect-limit"><strong>بررسی ایندکس URLها در گزارش</strong><select id="eacm-inspect-limit"><option value="0">فقط نتایج ذخیره‌شده</option><option value="200" selected>تا ۲۰۰ URL جدید</option><option value="500">تا ۵۰۰ URL جدید</option><option value="1000">تا ۱۰۰۰ URL جدید</option></select></label><button type="button" class="button button-primary button-hero" id="eacm-export-start">ساخت گزارش ZIP</button></div>
                <div id="eacm-export-status" class="eacm-export-status" hidden>
                    <div class="eacm-progress"><span id="eacm-progress-bar"></span></div>
                    <div class="eacm-progress-meta"><strong id="eacm-progress-text">۰٪</strong><span id="eacm-progress-message">آماده‌سازی...</span></div>
                    <ul id="eacm-progress-notes"></ul>
                    <a id="eacm-download" class="button button-primary" href="#" hidden>دانلود گزارش ZIP</a>
                    <button type="button" class="button button-link-delete" id="eacm-export-cancel">لغو گزارش</button>
                </div>
                <p class="description">برای تکمیل گزارش، صفحه را باز نگه دارید. اگر محدودیت زمان هاست فعال باشد، گزارش را در بازه‌های ۹۰ روزه بسازید.</p>
            </div>

            <div class="eacm-panel">
                <h2>۸. آخرین فعالیت‌ها</h2>
                <?php if ($logs) : ?>
                <table class="widefat striped eacm-log-table"><thead><tr><th>زمان (UTC)</th><th>منبع</th><th>وضعیت</th><th>پیام</th></tr></thead><tbody>
                <?php foreach ($logs as $log) : ?><tr><td><?php echo esc_html($log['created_at']); ?></td><td><?php echo esc_html($log['source']); ?></td><td><?php echo esc_html($log['status']); ?></td><td><?php echo esc_html($log['message']); ?></td></tr><?php endforeach; ?>
                </tbody></table>
                <?php else : ?><p class="description">هنوز گزارشی ثبت نشده است.</p><?php endif; ?>
            </div>
            <p class="eacm-footer">Eskandari Analytics Connector for MCP · GA4 + Search Console + MCP · نسخه <?php echo esc_html(EACM_VERSION); ?></p>
        </div>
        <?php
    }
}
