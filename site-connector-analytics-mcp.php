<?php
/**
 * Plugin Name: Site Connector – Analytics & MCP
 * Description: اتصال عمومی وردپرس به Google Analytics 4، Search Console و ابزارهای هوش مصنوعی از طریق MCP امن؛ امکانات فروش در صورت فعال بودن WooCommerce.
 * Version: 1.3.2
 * Author: Mohammad Amin Eskandari
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Text Domain: site-connector-analytics-mcp
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if (!defined('ABSPATH')) { exit; }

define('EPC_VERSION', '1.3.2');
define('EPC_FILE', __FILE__);
define('EPC_DIR', plugin_dir_path(__FILE__));
define('EPC_URL', plugin_dir_url(__FILE__));
define('EPC_OPTION', 'epc11_settings');
define('EPC_DB_VERSION', '1.3.0');
define('EPC_REST_NS', 'epc/v1'); // Legacy namespace retained for existing event-tracking integrations.
define('EPC_MCP_REST_NS', 'site-connector/v1');
define('EPC_MCP_LEGACY_REST_NS', 'epc/v1');
define('EPC_ADMIN_PAGE', 'wp-site-connector');

final class WP_Site_Connector {
    private static $instance = null;
    private $admin;
    private $google;
    private $mcp;
    private $tracker;
    private $exporter;

    public static function instance() {
        if (self::$instance === null) { self::$instance = new self(); }
        return self::$instance;
    }

    private function __construct() {
        require_once EPC_DIR . 'includes/class-epc-security.php';
        require_once EPC_DIR . 'includes/class-epc-google.php';
        require_once EPC_DIR . 'includes/class-epc-tracker.php';
        require_once EPC_DIR . 'includes/class-epc-exporter.php';
        require_once EPC_DIR . 'includes/class-epc-admin.php';
        require_once EPC_DIR . 'includes/class-epc-mcp.php';

        $this->migrate_settings();
        $this->google = new EPC_Google();
        $this->tracker = new EPC_Tracker();
        $this->exporter = new EPC_Exporter($this->google);
        $this->admin = new EPC_Admin($this->google, $this->exporter);
        $this->mcp = new EPC_MCP($this->google);

        add_action('rest_api_init', array($this->tracker, 'register_routes'));
        add_action('wp_enqueue_scripts', array($this->tracker, 'enqueue'));
        add_action('woocommerce_checkout_create_order', array($this->tracker, 'attach_attribution'), 20, 2);
        add_action('woocommerce_store_api_checkout_order_processed', array($this->tracker, 'attach_store_api_attribution'), 20, 1);
        add_action('admin_notices', array($this, 'woocommerce_notice'));
    }

    private function migrate_settings() {
        $installed = get_option('epc_plugin_version', '');
        if ($installed === EPC_VERSION) { return; }
        $s = EPC_Security::settings();
        // Earlier releases enabled visitor tracking by default. Require a fresh opt-in on upgrade.
        if (version_compare($installed, '1.3.1', '<')) {
            $s['track_events'] = '';
            $s['track_attribution'] = '';
        }
        // The removed marketplace integration is no longer used. Drop its stored secret,
        // but leave any historical marketplace database table untouched to avoid data loss.
        unset($s['torob_token_enc']);
        $defaults = array('mcp_enabled' => 0, 'mcp_write_enabled' => 0, 'mcp_private_read' => 0, 'mcp_token_hash' => '', 'mcp_allowed_origins' => '');
        foreach ($defaults as $key => $value) { if (!array_key_exists($key, $s)) { $s[$key] = $value; } }
        // Remove values that were tied to the original single-site installation.
        if (isset($s['ga4_property_id']) && (string) $s['ga4_property_id'] === '555036943') { $s['ga4_property_id'] = ''; }
        if (isset($s['gsc_site_url']) && strpos((string) $s['gsc_site_url'], 'electropas.com') !== false) { $s['gsc_site_url'] = home_url('/'); }
        if (empty($s['gsc_site_url'])) { $s['gsc_site_url'] = home_url('/'); }
        update_option(EPC_OPTION, $s, false);
        update_option('epc_plugin_version', EPC_VERSION, false);
    }

    public static function activate() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $events = $wpdb->prefix . 'epc_events';
        $logs = $wpdb->prefix . 'epc_logs';
        $sql1 = "CREATE TABLE $events (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            event_type varchar(64) NOT NULL,
            event_time datetime NOT NULL,
            event_date date NOT NULL,
            page_path text NOT NULL,
            product_id bigint(20) unsigned NOT NULL DEFAULT 0,
            session_id varchar(64) NOT NULL DEFAULT '',
            utm_source varchar(190) NOT NULL DEFAULT '',
            utm_medium varchar(190) NOT NULL DEFAULT '',
            utm_campaign varchar(190) NOT NULL DEFAULT '',
            referrer_host varchar(190) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            KEY event_date (event_date),
            KEY event_type (event_type),
            KEY product_id (product_id)
        ) $charset;";
        $sql3 = "CREATE TABLE $logs (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            source varchar(40) NOT NULL,
            status varchar(20) NOT NULL,
            message text NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY source (source),
            KEY created_at (created_at)
        ) $charset;";
        dbDelta($sql1); dbDelta($sql3);
        if (!get_option(EPC_OPTION)) {
            add_option(EPC_OPTION, array(
                'ga4_property_id' => '',
                'gsc_site_url' => home_url('/'),
                'google_client_id' => '',
                'google_client_secret_enc' => '',
                'google_refresh_token_enc' => '',
                'google_access_token_enc' => '',
                'google_token_expires' => 0,
                'mcp_enabled' => 0,
                'mcp_write_enabled' => 0,
                'mcp_private_read' => 0,
                'mcp_token_hash' => '',
                'mcp_allowed_origins' => '',
                'track_events' => '',
                'track_attribution' => '',
                'selector_inquiry' => '',
                'selector_call' => '',
                'selector_whatsapp' => '',
                'selector_joinchat' => '',
                'selector_form' => '',
            ), '', false);
        }
        update_option('epc_db_version', EPC_DB_VERSION, false);
    }

    public static function deactivate() {
        wp_clear_scheduled_hook('epc_daily_housekeeping');
    }

    public function woocommerce_notice() {
        if (!current_user_can('manage_options') || class_exists('WooCommerce')) { return; }
        if (!isset($_GET['page']) || sanitize_key(wp_unslash($_GET['page'])) !== EPC_ADMIN_PAGE) { return; }
        echo '<div class="notice notice-info"><p><strong>Site Connector:</strong> امکانات عمومی سایت، محتوا، MCP و اتصال‌های گوگل فعال هستند؛ گزارش محصولات و سفارش‌ها فقط با نصب و فعال‌بودن WooCommerce در دسترس خواهد بود.</p></div>'; 
    }
}

register_activation_hook(__FILE__, array('WP_Site_Connector', 'activate'));
register_deactivation_hook(__FILE__, array('WP_Site_Connector', 'deactivate'));
add_action('plugins_loaded', array('WP_Site_Connector', 'instance'));

// Declare compatibility with WP Consent API when it is installed.
add_filter('wp_consent_api_registered_' . plugin_basename(__FILE__), '__return_true');

/**
 * Add a privacy policy suggestion describing the plugin's local data handling
 * and the optional external Google and MCP integrations.
 */
function epc11_add_privacy_policy_content() {
    if (!function_exists('wp_add_privacy_policy_content')) {
        return;
    }

    $content = '<p>Site Connector keeps its analytics event records in this WordPress site\'s database. When event tracking is enabled by an administrator and the site\'s WP Consent API reports that the statistics category is allowed, the plugin may record event type, date and time, page path, product ID, a random session identifier, referring domain, and UTM campaign parameters.</p>';
    $content .= '<p>The optional tracking feature uses the first-party cookies <code>epc_sid</code> and <code>epc_attribution</code>, which may remain in the visitor\'s browser for up to 30 days. If WooCommerce attribution is enabled, attribution values may also be stored in order metadata. Tracking is disabled by default and does not run unless a consent type is configured and the statistics category is allowed.</p>';
    $content .= '<p>Event and attribution records are stored on this site and are not sent to the plugin author. The site owner is responsible for choosing an appropriate retention period and explaining this processing to visitors.</p>';
    $content .= '<p>If an administrator configures Google Analytics 4 or Google Search Console, the plugin communicates with Google OAuth and reporting APIs to exchange authorization tokens and retrieve the reports requested by the administrator. Google\'s privacy information is available at <a href="https://policies.google.com/privacy">Google Privacy Policy</a>.</p>';
    $content .= '<p>The MCP endpoint is disabled by default. If an administrator enables it and shares its Bearer token with an AI client, that client can request the site information allowed by the plugin\'s settings. Information returned to that client is then subject to the client provider\'s privacy practices.</p>';

    wp_add_privacy_policy_content('Site Connector – Analytics & MCP', wp_kses_post($content));
}
add_action('admin_init', 'epc11_add_privacy_policy_content');

