<?php
if (!defined('ABSPATH')) { exit; }

class SCA_MCP_Security {
    public static function key() {
        $base = (defined('AUTH_KEY') ? AUTH_KEY : wp_salt('auth')) . '|' . (defined('SECURE_AUTH_KEY') ? SECURE_AUTH_KEY : wp_salt('secure_auth')) . '|' . wp_salt('nonce');
        return hash('sha256', $base, true);
    }

    public static function encrypt($plain) {
        if ($plain === '' || $plain === null) { return ''; }
        if (!function_exists('openssl_encrypt')) { return new WP_Error('epc_crypto_missing', 'افزونه PHP OpenSSL روی هاست فعال نیست.'); }
        $iv = random_bytes(12); $tag = '';
        $cipher = openssl_encrypt((string) $plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) { return new WP_Error('epc_crypto_failed', 'رمزنگاری اطلاعات محرمانه انجام نشد.'); }
        return 'gcm:' . base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt($payload) {
        if (!$payload) { return ''; }
        if (strpos($payload, 'gcm:') !== 0 || !function_exists('openssl_decrypt')) { return ''; }
        $raw = base64_decode(substr($payload, 4), true);
        if ($raw === false || strlen($raw) < 29) { return ''; }
        $iv = substr($raw, 0, 12); $tag = substr($raw, 12, 16); $cipher = substr($raw, 28);
        $value = openssl_decrypt($cipher, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        return $value === false ? '' : $value;
    }

    public static function settings() {
        $settings = get_option(SCA_MCP_OPTION, array());
        return is_array($settings) ? $settings : array();
    }

    public static function secret($key) {
        $s = self::settings();
        return self::decrypt(isset($s[$key]) ? $s[$key] : '');
    }

    public static function log($source, $status, $message) {
        global $wpdb;
        $table = $wpdb->prefix . 'epc_logs';
        $wpdb->insert($table, array(
            'source' => sanitize_key($source),
            'status' => sanitize_key($status),
            'message' => sanitize_textarea_field($message),
            'created_at' => current_time('mysql', true),
        ), array('%s','%s','%s','%s'));
    }

    public static function redirect_notice($message, $type = 'success') {
        $url = add_query_arg(array('page' => SCA_MCP_ADMIN_PAGE, 'epc_notice' => rawurlencode($message), 'epc_notice_type' => sanitize_key($type)), admin_url('options-general.php'));
        wp_safe_redirect($url);
        exit;
    }
}
