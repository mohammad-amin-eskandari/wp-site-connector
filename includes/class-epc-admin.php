<?php
if (!defined('ABSPATH')) { exit; }

class SCA_MCP_Admin {
    private $google;
    private $exporter;

    public function __construct($google, $exporter) {
        $this->google = $google; $this->exporter = $exporter;
        add_action('admin_menu', array($this, 'menu'));
        add_action('admin_enqueue_scripts', array($this, 'assets'));
        add_action('admin_post_epc_save_settings', array($this, 'save_settings'));
        add_action('admin_post_epc_google_connect', array($this, 'google_connect'));
        add_action('admin_post_epc_google_callback', array($this, 'google_callback'));
        add_action('admin_post_epc_google_disconnect', array($this, 'google_disconnect'));
        add_action('admin_post_epc_google_test', array($this, 'google_test'));
        add_action('admin_post_epc_mcp_rotate_token', array($this, 'mcp_rotate_token'));
    }

    public function menu() {
        add_options_page('Site Connector – Analytics & MCP', 'Site Connector', 'manage_options', SCA_MCP_ADMIN_PAGE, array($this, 'render'));
    }

    public function assets($hook) {
        if ($hook !== 'settings_page_' . SCA_MCP_ADMIN_PAGE) { return; }
        wp_enqueue_style('epc-admin', SCA_MCP_URL . 'assets/admin.css', array(), SCA_MCP_VERSION);
        wp_enqueue_script('epc-admin', SCA_MCP_URL . 'assets/admin.js', array(), SCA_MCP_VERSION, true);
        wp_localize_script('epc-admin', 'SCA_MCP_ADMIN', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('epc_export_nonce'),
            'strings' => array('starting' => 'در حال آماده‌سازی...', 'working' => 'در حال دریافت اطلاعات...', 'done' => 'گزارش آماده شد.', 'failed' => 'ساخت گزارش ناموفق بود.'),
        ));
    }

    public function save_settings() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        check_admin_referer('epc_save_settings');
        $s = SCA_MCP_Security::settings();
        $s['google_client_id'] = isset($_POST['google_client_id']) ? sanitize_text_field(wp_unslash($_POST['google_client_id'])) : '';
        $s['ga4_property_id'] = isset($_POST['ga4_property_id']) ? preg_replace('/[^0-9]/', '', sanitize_text_field(wp_unslash($_POST['ga4_property_id']))) : '';
        $gsc = isset($_POST['gsc_site_url']) ? trim(esc_url_raw(wp_unslash($_POST['gsc_site_url']))) : '';
        $s['gsc_site_url'] = $gsc;
        foreach (array('google_client_secret' => 'google_client_secret_enc') as $input => $store) {
            $value = isset($_POST[$input]) ? trim((string) wp_unslash($_POST[$input])) : '';
            if ($value !== '') {
                $encrypted = SCA_MCP_Security::encrypt($value);
                if (is_wp_error($encrypted)) { SCA_MCP_Security::redirect_notice($encrypted->get_error_message(), 'error'); }
                $s[$store] = $encrypted;
            }
        }
        $s['track_events'] = !empty($_POST['track_events']) ? '1' : '';
        $s['track_attribution'] = !empty($_POST['track_attribution']) ? '1' : '';
        $s['selector_inquiry'] = isset($_POST['selector_inquiry']) ? sanitize_text_field(wp_unslash($_POST['selector_inquiry'])) : '';
        $s['selector_call'] = isset($_POST['selector_call']) ? sanitize_text_field(wp_unslash($_POST['selector_call'])) : '';
        $s['selector_whatsapp'] = isset($_POST['selector_whatsapp']) ? sanitize_text_field(wp_unslash($_POST['selector_whatsapp'])) : '';
        $s['selector_joinchat'] = isset($_POST['selector_joinchat']) ? sanitize_text_field(wp_unslash($_POST['selector_joinchat'])) : '';
        $s['selector_form'] = isset($_POST['selector_form']) ? sanitize_text_field(wp_unslash($_POST['selector_form'])) : '';
        $s['mcp_enabled'] = !empty($_POST['mcp_enabled']) ? 1 : 0;
        $s['mcp_write_enabled'] = !empty($_POST['mcp_write_enabled']) ? 1 : 0;
        $s['mcp_private_read'] = !empty($_POST['mcp_private_read']) ? 1 : 0;
        $raw_origins = isset($_POST['mcp_allowed_origins']) ? sanitize_textarea_field(wp_unslash($_POST['mcp_allowed_origins'])) : '';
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
        update_option(SCA_MCP_OPTION, $s, false);
        SCA_MCP_Security::log('settings', 'success', 'تنظیمات افزونه ذخیره شد.');
        SCA_MCP_Security::redirect_notice('تنظیمات با موفقیت ذخیره شد.');
    }

    public function google_connect() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        check_admin_referer('epc_google_connect');
        $url = $this->google->connect_url();
        if (is_wp_error($url)) { SCA_MCP_Security::redirect_notice($url->get_error_message(), 'error'); }
        // The destination is a fixed Google OAuth endpoint generated by SCA_MCP_Google.
        wp_redirect($url, 302, 'Site Connector – Analytics & MCP'); exit;
    }

    public function google_callback() { $this->google->handle_callback(); }

    public function google_disconnect() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        check_admin_referer('epc_google_disconnect');
        $this->google->disconnect();
        SCA_MCP_Security::log('google', 'warning', 'اتصال Google قطع شد.');
        SCA_MCP_Security::redirect_notice('اتصال گوگل قطع شد.');
    }

    public function google_test() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        check_admin_referer('epc_google_test');
        $result = $this->google->test_connection();
        if (is_wp_error($result)) {
            SCA_MCP_Security::log('google', 'error', $result->get_error_message());
            SCA_MCP_Security::redirect_notice('آزمایش اتصال گوگل ناموفق بود: ' . $result->get_error_message(), 'error');
        }
        SCA_MCP_Security::log('google', 'success', 'اتصال GA4 و Search Console آزمایش شد.');
        SCA_MCP_Security::redirect_notice('اتصال گوگل موفق است. ردیف‌های آزمایشی GA4: ' . $result['ga4_rows'] . '؛ Search Console: ' . $result['gsc_rows']);
    }

    public function mcp_rotate_token() {
        if (!current_user_can('manage_options')) { wp_die('دسترسی غیرمجاز.', 403); }
        check_admin_referer('epc_mcp_rotate_token');
        try { $token = 'epcmcp_' . bin2hex(random_bytes(32)); }
        catch (Exception $e) { SCA_MCP_Security::redirect_notice('تولید توکن امن ناموفق بود؛ وضعیت OpenSSL/منبع تصادفی هاست را بررسی کنید.', 'error'); }
        $s = SCA_MCP_Security::settings();
        $s['mcp_token_hash'] = hash('sha256', $token);
        $s['mcp_enabled'] = 1;
        update_option(SCA_MCP_OPTION, $s, false);
        set_transient('epc_mcp_new_token_' . get_current_user_id(), $token, 15 * MINUTE_IN_SECONDS);
        SCA_MCP_Security::log('mcp', 'success', 'MCP bearer token generated/rotated by an administrator.');
        SCA_MCP_Security::redirect_notice('توکن MCP ساخته شد. آن را همین حالا کپی و در جای امن ذخیره کنید؛ فقط یک بار نمایش داده می‌شود.');
    }

    private function status_badge($ok, $yes = 'متصل', $no = 'متصل نیست') {
        return '<span class="epc-badge ' . ($ok ? 'is-ok' : 'is-off') . '">' . esc_html($ok ? $yes : $no) . '</span>';
    }

    public function render() {
        if (!current_user_can('manage_options')) { return; }
        $s = SCA_MCP_Security::settings();
        $google_ok = $this->google->is_connected();
        $mcp_enabled = !empty($s['mcp_enabled']) && !empty($s['mcp_token_hash']);
        $mcp_token_new = get_transient('epc_mcp_new_token_' . get_current_user_id());
        if ($mcp_token_new) { delete_transient('epc_mcp_new_token_' . get_current_user_id()); }
        global $wpdb;
        $event_count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $wpdb->prefix . 'epc_events');
        $logs = $wpdb->get_results('SELECT * FROM ' . $wpdb->prefix . 'epc_logs ORDER BY id DESC LIMIT 8', ARRAY_A);
        $notice = isset($_GET['epc_notice']) ? sanitize_text_field(wp_unslash($_GET['epc_notice'])) : '';
        $notice_type = isset($_GET['epc_notice_type']) && $_GET['epc_notice_type'] === 'error' ? 'error' : 'success';
        $redirect = $this->google->redirect_uri();
        $mcp_endpoint = rest_url(SCA_MCP_REST_NS . '/mcp');
        ?>
        <div class="wrap epc-wrap">
            <div class="epc-header"><div><span class="epc-kicker">SITE CONNECTOR · ANALYTICS + MCP</span><h1>اتصال و گزارش‌گیری سایت <small>نسخه <?php echo esc_html(SCA_MCP_VERSION); ?></small></h1><p>اتصال GA4، Search Console و ایجنت‌های هوش مصنوعی از طریق MCP امن</p></div><div class="epc-header-mark">SC</div></div>
            <?php if ($notice) : ?><div class="notice notice-<?php echo esc_attr($notice_type); ?> is-dismissible"><p><?php echo esc_html($notice); ?></p></div><?php endif; ?>
            <div class="epc-status-grid">
                <div class="epc-status-card"><span>Google Analytics + Search Console</span><?php echo $this->status_badge($google_ok); ?><small>OAuth 2.0 · Read Only</small></div>
                <div class="epc-status-card"><span>درگاه MCP</span><?php echo $this->status_badge($mcp_enabled); ?><small>اتصال ایجنت‌ها و ابزارهای هوش مصنوعی</small></div>
                <div class="epc-status-card"><span>رویدادهای سایت</span><strong><?php echo esc_html(number_format_i18n($event_count)); ?></strong><small>تماس، استعلام و پیام‌رسان</small></div>
            </div>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="epc-panel">
                <input type="hidden" name="action" value="epc_save_settings">
                <?php wp_nonce_field('epc_save_settings'); ?>
                <h2>۱. تنظیمات Google Analytics و Search Console</h2>
                <div class="epc-section-title"><span>اتصال گوگل</span><?php echo $this->status_badge($google_ok); ?></div>
                <p class="description">این دو سرویس با یک مجوز OAuth فقط‌خواندنی متصل می‌شوند. Client Secret و توکن‌ها رمزنگاری می‌شوند.</p>
                <div class="epc-form-grid">
                    <label><strong>Google OAuth Client ID</strong><input type="text" name="google_client_id" value="<?php echo esc_attr(isset($s['google_client_id']) ? $s['google_client_id'] : ''); ?>" placeholder="xxxx.apps.googleusercontent.com" dir="ltr"></label>
                    <label><strong>Google OAuth Client Secret</strong><input type="password" name="google_client_secret" value="" placeholder="<?php echo SCA_MCP_Security::secret('google_client_secret_enc') ? 'ذخیره شده؛ برای حفظ مقدار خالی بگذارید' : 'GOCSPX-...'; ?>" autocomplete="new-password" dir="ltr"><small>برای تغییر، مقدار جدید وارد کنید.</small></label>
                    <label><strong>GA4 Property ID</strong><input type="text" name="ga4_property_id" value="<?php echo esc_attr(isset($s['ga4_property_id']) ? $s['ga4_property_id'] : ''); ?>" dir="ltr"><small>شناسه عددی Property، نه Measurement ID.</small></label>
                    <label><strong>Search Console Property URL</strong><input type="url" name="gsc_site_url" value="<?php echo esc_attr(isset($s['gsc_site_url']) ? $s['gsc_site_url'] : home_url('/')); ?>" dir="ltr"><small>آدرس دقیق Property ثبت‌شده در سرچ کنسول.</small></label>
                </div>
                <div class="epc-callback"><strong>Authorized redirect URI</strong><code><?php echo esc_html($redirect); ?></code><button type="button" class="button epc-copy" data-copy="<?php echo esc_attr($redirect); ?>">کپی آدرس</button></div>
                <div class="epc-check-grid epc-google-actions">
                    <label>پس از ذخیره تنظیمات، از دکمه‌های اتصال و آزمایش گوگل در بخش بعدی استفاده کنید.</label>
                </div>

                <hr>
                <h2>۲. رهگیری رویدادها و انتساب ورودی</h2>
                <p class="description">این دو قابلیت به‌صورت پیش‌فرض خاموش هستند. برای اجرا، باید یک سامانه مدیریت رضایت سازگار با <a href="https://wordpress.org/plugins/wp-consent-api/" target="_blank" rel="noopener noreferrer">WP Consent API</a> فعال باشد، نوع رضایت سایت تعیین شده باشد و دسته «statistics» برای بازدیدکننده مجاز باشد. در نبود رضایت معتبر، کد رهگیری اجرا نمی‌شود.</p>
                <div class="epc-check-grid">
                    <label><input type="checkbox" name="track_events" value="1" <?php checked(!empty($s['track_events'])); ?>> فعال‌سازی ثبت رویدادهای سایت (تماس، استعلام، واتساپ و فرم)</label>
                    <label><input type="checkbox" name="track_attribution" value="1" <?php checked(!empty($s['track_attribution'])); ?>> فعال‌سازی انتساب ورودی (UTM، مسیر ورود و دامنه ارجاع‌دهنده)</label>
                </div>

                <hr>
                <h2>۳. درگاه MCP برای هوش مصنوعی و ایجنت‌ها</h2>
                <p class="description">برای اتصال MCP، endpoint و توکن Bearer را به کلاینت بدهید. توکن را داخل URL نگذارید و فقط به ایجنت‌هایی بدهید که به آن‌ها اعتماد دارید.</p>
                <div class="epc-check-grid">
                    <label><input type="checkbox" name="mcp_enabled" value="1" <?php checked(!empty($s['mcp_enabled'])); ?>> فعال‌بودن درگاه MCP</label>
                    <label><input type="checkbox" name="mcp_private_read" value="1" <?php checked(!empty($s['mcp_private_read'])); ?>> اجازه خواندن پیش‌نویس‌ها و محتوای خصوصی</label>
                    <label><input type="checkbox" name="mcp_write_enabled" value="1" <?php checked(!empty($s['mcp_write_enabled'])); ?>> فعال‌کردن ابزارهای نوشتن محتوا</label>
                </div>
                <label class="epc-origin-field"><strong>Originهای مجاز (اختیاری؛ هر خط یک Origin کامل)</strong><textarea name="mcp_allowed_origins" rows="3" dir="ltr" placeholder="https://your-agent.example"><?php echo esc_textarea(isset($s['mcp_allowed_origins']) ? $s['mcp_allowed_origins'] : ''); ?></textarea><small>برای کلاینت‌های مرورگری فقط Origin دقیق را وارد کنید؛ ستاره (*) مجاز نیست. اتصال‌های سروربه‌سرور معمولاً نیازی به Origin ندارند.</small></label>
                <p class="submit"><button class="button button-primary button-hero">ذخیره تنظیمات</button></p>
            </form>

            <div class="epc-panel epc-mcp-panel">
                <h2>۴. آدرس MCP و توکن اتصال</h2>
                <div class="epc-callback"><strong>MCP Endpoint</strong><code><?php echo esc_html($mcp_endpoint); ?></code><button type="button" class="button epc-copy" data-copy="<?php echo esc_attr($mcp_endpoint); ?>">کپی آدرس</button></div>
                <p><strong>روش احراز هویت:</strong> <code>Authorization: Bearer YOUR_MCP_TOKEN</code></p>
                <?php if ($mcp_token_new) : ?>
                    <div class="notice notice-success inline"><p><strong>توکن جدید؛ همین حالا کپی کنید، پس از خروج از این صفحه دوباره نمایش داده نمی‌شود:</strong></p><code class="epc-token-value"><?php echo esc_html($mcp_token_new); ?></code> <button type="button" class="button epc-copy" data-copy="<?php echo esc_attr($mcp_token_new); ?>">کپی توکن</button></div>
                <?php endif; ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="epc-mcp-token-form">
                    <input type="hidden" name="action" value="epc_mcp_rotate_token"><?php wp_nonce_field('epc_mcp_rotate_token'); ?>
                    <button class="button button-secondary"><?php echo !empty($s['mcp_token_hash']) ? 'ساخت/تعویض توکن MCP' : 'ساخت توکن MCP'; ?></button>
                    <span class="description">تعویض توکن، اتصال تمام کلاینت‌های استفاده‌کننده از توکن قبلی را قطع می‌کند.</span>
                </form>
                <p><strong>ابزارهای خواندنی:</strong> مشخصات پایهٔ سایت، جست‌وجو و خواندن محتوا، گزارش GA4، گزارش Search Console و رویدادهای ثبت‌شده. ابزارهای محصول و سفارش فقط در صورت فعال‌بودن WooCommerce در دسترس‌اند.</p>
                <p><strong>ابزارهای نوشتن (اختیاری):</strong> ساخت/ویرایش پیش‌نویس‌ها؛ در صورت فعال‌بودن WooCommerce، تغییر عنوان/توضیحات محصول نیز در دسترس است. قیمت، موجودی، سفارش‌ها، کاربران، افزونه‌ها، تنظیمات حساس و اجرای کد از طریق این درگاه تغییر نمی‌کنند.</p>
                <p class="description">این افزونه MCP Streamable HTTP را با JSON-RPC روی POST ارائه می‌کند. کلاینت باید از MCP remote endpoint و هدر Authorization/Bearer پشتیبانی کند.</p>
            </div>

            <div class="epc-panel">
                <h2>۵. اتصال و آزمایش Google</h2>
                <div class="epc-actions">
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="epc_google_connect"><?php wp_nonce_field('epc_google_connect'); ?>
                        <button class="button button-primary" <?php disabled(empty($s['google_client_id']) || !SCA_MCP_Security::secret('google_client_secret_enc')); ?>>اتصال / تأیید مجوز گوگل</button>
                    </form>
                    <?php if ($google_ok) : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="epc_google_test"><?php wp_nonce_field('epc_google_test'); ?><button class="button">آزمایش GA4 و Search Console</button></form>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="epc_google_disconnect"><?php wp_nonce_field('epc_google_disconnect'); ?><button class="button button-link-delete" onclick="return confirm('اتصال گوگل قطع شود؟')">قطع اتصال گوگل</button></form>
                    <?php endif; ?>
                </div>
            </div>

            <div class="epc-panel epc-export-panel">
                <h2>۶. تهیه گزارش مخصوص ChatGPT</h2>
                <p>گزارش ZIP شامل CSV و JSON برای داده‌های GA4، Search Console و رویدادهای سایت ساخته می‌شود؛ در صورت فعال‌بودن WooCommerce، گزارش فروش نیز به آن اضافه می‌شود. اطلاعات شخصی مشتریان در خروجی قرار نمی‌گیرد.</p>
                <div class="epc-export-controls"><label for="epc-days"><strong>بازه گزارش</strong><select id="epc-days"><option value="365" selected>۳۶۵ روز کامل اخیر (تا دیروز)</option><option value="90">۹۰ روز</option><option value="30">۳۰ روز</option><option value="7">۷ روز</option></select></label><button type="button" class="button button-primary button-hero" id="epc-export-start">ساخت گزارش ZIP</button></div>
                <div id="epc-export-status" class="epc-export-status" hidden>
                    <div class="epc-progress"><span id="epc-progress-bar"></span></div>
                    <div class="epc-progress-meta"><strong id="epc-progress-text">۰٪</strong><span id="epc-progress-message">آماده‌سازی...</span></div>
                    <ul id="epc-progress-notes"></ul>
                    <a id="epc-download" class="button button-primary" href="#" hidden>دانلود گزارش ZIP</a>
                    <button type="button" class="button button-link-delete" id="epc-export-cancel">لغو گزارش</button>
                </div>
                <p class="description">برای تکمیل گزارش، صفحه را باز نگه دارید. اگر محدودیت زمان هاست فعال باشد، گزارش را در بازه‌های ۹۰ روزه بسازید.</p>
            </div>

            <div class="epc-panel">
                <h2>۷. آخرین فعالیت‌ها</h2>
                <?php if ($logs) : ?>
                <table class="widefat striped epc-log-table"><thead><tr><th>زمان (UTC)</th><th>منبع</th><th>وضعیت</th><th>پیام</th></tr></thead><tbody>
                <?php foreach ($logs as $log) : ?><tr><td><?php echo esc_html($log['created_at']); ?></td><td><?php echo esc_html($log['source']); ?></td><td><?php echo esc_html($log['status']); ?></td><td><?php echo esc_html($log['message']); ?></td></tr><?php endforeach; ?>
                </tbody></table>
                <?php else : ?><p class="description">هنوز گزارشی ثبت نشده است.</p><?php endif; ?>
            </div>
            <p class="epc-footer">Site Connector – Analytics & MCP · GA4 + Search Console + MCP · نسخه <?php echo esc_html(SCA_MCP_VERSION); ?></p>
        </div>
        <?php
    }
}
