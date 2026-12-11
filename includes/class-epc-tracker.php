<?php
if (!defined('ABSPATH')) { exit; }

class SCA_MCP_Tracker {
    public function register_routes() {
        register_rest_route(SCA_MCP_REST_NS, '/event', array(
            'methods' => 'POST',
            'callback' => array($this, 'record_event'),
            'permission_callback' => '__return_true',
            'args' => array('event_type' => array('required' => true, 'type' => 'string')),
        ));
    }

    public function enqueue() {
        if (is_admin()) { return; }
        $s = SCA_MCP_Security::settings();
        if (empty($s['track_events']) && empty($s['track_attribution'])) { return; }
        // Require WP Consent API. The front-end script checks visitor consent and supports
        // consent managers that define the consent type dynamically in JavaScript.
        if (!function_exists('wp_has_consent')) { return; }
        wp_enqueue_script('epc-tracking', SCA_MCP_URL . 'assets/tracking.js', array('wp-consent-api'), SCA_MCP_VERSION, true);
        wp_localize_script('epc-tracking', 'SCA_MCP_TRACK', array(
            'endpoint' => esc_url_raw(rest_url(SCA_MCP_REST_NS . '/event')),
            'enabled' => !empty($s['track_events']),
            'attribution' => !empty($s['track_attribution']),
            'selectors' => array(
                'inquiry' => isset($s['selector_inquiry']) ? $s['selector_inquiry'] : '',
                'call' => isset($s['selector_call']) ? $s['selector_call'] : '',
                'whatsapp' => isset($s['selector_whatsapp']) ? $s['selector_whatsapp'] : '',
                'joinchat' => isset($s['selector_joinchat']) ? $s['selector_joinchat'] : '',
                'form' => isset($s['selector_form']) ? $s['selector_form'] : '',
            ),
        ));
    }

    public function record_event($request) {
        global $wpdb;
        $allowed = array('call_click','price_inquiry_click','whatsapp_click','joinchat_click','form_submit_attempt','custom_click');
        $type = sanitize_key($request->get_param('event_type'));
        if (!in_array($type, $allowed, true)) { return new WP_Error('epc_event_type', 'نوع رویداد مجاز نیست.', array('status' => 400)); }
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $rate_key = 'epc_evt_' . substr(hash_hmac('sha256', $ip, wp_salt('nonce')), 0, 24);
        $count = (int) get_transient($rate_key);
        if ($count >= 120) { return new WP_Error('epc_rate_limit', 'تعداد درخواست بیش از حد مجاز است.', array('status' => 429)); }
        set_transient($rate_key, $count + 1, 5 * MINUTE_IN_SECONDS);

        $path = (string) $request->get_param('page_path');
        $path = wp_parse_url($path, PHP_URL_PATH);
        if (!$path) { $path = '/'; }
        $path = substr(sanitize_text_field($path), 0, 900);
        $sid = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $request->get_param('session_id'));
        $sid = substr($sid, 0, 64);
        $cookie_sid = isset($_COOKIE['epc_sid']) ? preg_replace('/[^a-zA-Z0-9_-]/', '', (string) wp_unslash($_COOKIE['epc_sid'])) : '';
        $cookie_sid = substr($cookie_sid, 0, 64);
        if (!$sid || !$cookie_sid || !hash_equals($cookie_sid, $sid)) {
            return new WP_Error('epc_consent_required', 'رضایت آمار یا شناسه نشست معتبر وجود ندارد.', array('status' => 403));
        }
        $product_id = absint($request->get_param('product_id'));
        $utm = array();
        foreach (array('utm_source','utm_medium','utm_campaign') as $key) { $utm[$key] = substr(sanitize_text_field((string) $request->get_param($key)), 0, 190); }
        $host = sanitize_text_field((string) $request->get_param('referrer_host'));
        $host = preg_replace('/[^a-zA-Z0-9.\-:]/', '', $host);
        $table = $wpdb->prefix . 'epc_events';
        $wpdb->insert($table, array(
            'event_type' => $type,
            'event_time' => current_time('mysql', true),
            'event_date' => current_time('Y-m-d'),
            'page_path' => $path,
            'product_id' => $product_id,
            'session_id' => $sid,
            'utm_source' => $utm['utm_source'],
            'utm_medium' => $utm['utm_medium'],
            'utm_campaign' => $utm['utm_campaign'],
            'referrer_host' => substr($host, 0, 190),
        ), array('%s','%s','%s','%s','%d','%s','%s','%s','%s','%s'));
        return rest_ensure_response(array('success' => true));
    }

    private function attribution_cookie() {
        if (empty($_COOKIE['epc_attribution'])) { return array(); }
        $raw = rawurldecode(wp_unslash($_COOKIE['epc_attribution']));
        $data = json_decode($raw, true);
        if (!is_array($data)) { return array(); }
        $out = array();
        foreach (array('session_id','utm_source','utm_medium','utm_campaign','landing_path','referrer_host') as $key) {
            $out[$key] = isset($data[$key]) ? sanitize_text_field($data[$key]) : '';
        }
        $out['landing_path'] = substr((string) wp_parse_url($out['landing_path'], PHP_URL_PATH), 0, 900);
        $out['session_id'] = substr(preg_replace('/[^a-zA-Z0-9_-]/', '', $out['session_id']), 0, 64);
        $out['referrer_host'] = preg_replace('/[^a-zA-Z0-9.\-:]/', '', $out['referrer_host']);
        return $out;
    }

    public function attach_attribution($order, $data) {
        $s = SCA_MCP_Security::settings();
        if (empty($s['track_attribution']) || !is_object($order)) { return; }
        $a = $this->attribution_cookie();
        foreach ($a as $key => $value) { if ($value !== '') { $order->update_meta_data('_epc_' . $key, $value); } }
    }

    public function attach_store_api_attribution($order) {
        if (is_numeric($order)) { $order = wc_get_order($order); }
        if (!$order) { return; }
        $this->attach_attribution($order, array());
        $order->save();
    }
}
