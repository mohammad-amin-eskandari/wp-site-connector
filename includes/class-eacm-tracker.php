<?php
if (!defined('ABSPATH')) { exit; }

class EACM_Tracker {
    private function allowed_event_types() {
        return array('call_click', 'price_inquiry_click', 'whatsapp_click', 'joinchat_click', 'form_submit_attempt', 'custom_click');
    }

    public function register_routes() {
        $settings = EACM_Security::settings();
        if (empty($settings['track_events'])) { return; }

        $args = array(
            'event_type' => array(
                'required' => true,
                'type' => 'string',
                'validate_callback' => array($this, 'validate_event_type'),
                'sanitize_callback' => 'sanitize_key',
            ),
            'page_path' => array(
                'required' => false,
                'type' => 'string',
                'default' => '/',
                'validate_callback' => function ($value) { return is_string($value) && strlen($value) <= 2048; },
                'sanitize_callback' => array($this, 'sanitize_page_path'),
            ),
            'product_id' => array(
                'required' => false,
                'type' => 'integer',
                'default' => 0,
                'validate_callback' => function ($value) { return is_numeric($value) && (int) $value >= 0; },
                'sanitize_callback' => 'absint',
            ),
            'session_id' => array(
                'required' => true,
                'type' => 'string',
                'validate_callback' => function ($value) { return is_string($value) && (bool) preg_match('/^[a-f0-9]{32}$/i', $value); },
                'sanitize_callback' => function ($value) { return strtolower((string) $value); },
            ),
            'utm_source' => $this->string_argument(190),
            'utm_medium' => $this->string_argument(190),
            'utm_campaign' => $this->string_argument(190),
            'referrer_host' => array(
                'required' => false,
                'type' => 'string',
                'default' => '',
                'validate_callback' => function ($value) { return is_string($value) && strlen($value) <= 190 && ('' === $value || (bool) preg_match('/^[a-z0-9.\-:]+$/i', $value)); },
                'sanitize_callback' => array($this, 'sanitize_referrer_host'),
            ),
        );

        $route = array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array($this, 'record_event'),
            'permission_callback' => array($this, 'authorize_event_request'),
            'args' => $args,
        );

        foreach (array_unique(array(EACM_REST_NS, EACM_LEGACY_REST_NS, EACM_PREVIOUS_REST_NS)) as $namespace) {
            register_rest_route($namespace, '/event', $route);
        }
    }

    private function string_argument($max_length) {
        return array(
            'required' => false,
            'type' => 'string',
            'default' => '',
            'validate_callback' => function ($value) use ($max_length) { return is_string($value) && strlen($value) <= $max_length; },
            'sanitize_callback' => function ($value) use ($max_length) { return substr(sanitize_text_field($value), 0, $max_length); },
        );
    }

    public function validate_event_type($value) {
        return is_string($value) && in_array($value, $this->allowed_event_types(), true);
    }

    public function sanitize_page_path($value) {
        $path = wp_parse_url((string) $value, PHP_URL_PATH);
        if (!is_string($path) || '' === $path) { return '/'; }
        return substr(sanitize_text_field($path), 0, 900);
    }

    public function sanitize_referrer_host($value) {
        $host = sanitize_text_field((string) $value);
        $host = preg_replace('/[^a-zA-Z0-9.\-:]/', '', $host);
        return substr($host, 0, 190);
    }

    public function authorize_event_request($request) {
        $settings = EACM_Security::settings();
        if (empty($settings['track_events'])) {
            return new WP_Error('eacm_tracking_disabled', 'ثبت رویدادها غیرفعال است.', array('status' => 403));
        }

        if (!function_exists('wp_has_consent') || !wp_has_consent('statistics')) {
            return new WP_Error('eacm_consent_required', 'رضایت آماری معتبر از طریق WP Consent API وجود ندارد.', array('status' => 403));
        }

        $nonce = $request->get_header('x-eacm-nonce');
        if (!$nonce) { $nonce = $request->get_param('_eacm_nonce'); }
        if (!is_string($nonce) || '' === $nonce || !wp_verify_nonce(sanitize_text_field($nonce), 'eacm_track_event')) {
            return new WP_Error('eacm_invalid_nonce', 'اعتبار درخواست رهگیری تأیید نشد.', array('status' => 403));
        }

        $session_value = $request->get_param('session_id');
        $session_id = is_string($session_value) ? strtolower($session_value) : '';
        $cookie_value = isset($_COOKIE['eacm_sid']) && is_string($_COOKIE['eacm_sid']) ? wp_unslash($_COOKIE['eacm_sid']) : '';
        $cookie_session = strtolower(sanitize_text_field($cookie_value));
        if (!preg_match('/^[a-f0-9]{32}$/', $session_id) || !$cookie_session || !hash_equals($cookie_session, $session_id)) {
            return new WP_Error('eacm_session_invalid', 'شناسه نشست یا رضایت آماری معتبر نیست.', array('status' => 403));
        }

        return true;
    }

    public function enqueue() {
        if (is_admin()) { return; }
        $settings = EACM_Security::settings();
        $track_events = !empty($settings['track_events']);
        $track_attribution = !empty($settings['track_attribution']);
        if (!$track_events && !$track_attribution) { return; }
        if (!function_exists('wp_has_consent')) { return; }

        if ($track_attribution) {
            wp_enqueue_script('eacm-attribution', EACM_URL . 'assets/attribution.js', array('wp-consent-api'), EACM_VERSION, true);
            wp_localize_script('eacm-attribution', 'EACM_ATTRIBUTION', array('enabled' => true));
        }

        // Do not load the event-tracking script or register its REST route when event tracking is off.
        if ($track_events) {
            $dependencies = array('wp-consent-api');
            if ($track_attribution) { $dependencies[] = 'eacm-attribution'; }
            wp_enqueue_script('eacm-tracking', EACM_URL . 'assets/tracking.js', $dependencies, EACM_VERSION, true);
            wp_localize_script('eacm-tracking', 'EACM_TRACK', array(
                'endpoint' => esc_url_raw(rest_url(EACM_REST_NS . '/event')),
                'nonce' => wp_create_nonce('eacm_track_event'),
                'enabled' => true,
                'selectors' => array(
                    'inquiry' => isset($settings['selector_inquiry']) ? $settings['selector_inquiry'] : '',
                    'call' => isset($settings['selector_call']) ? $settings['selector_call'] : '',
                    'whatsapp' => isset($settings['selector_whatsapp']) ? $settings['selector_whatsapp'] : '',
                    'joinchat' => isset($settings['selector_joinchat']) ? $settings['selector_joinchat'] : '',
                    'form' => isset($settings['selector_form']) ? $settings['selector_form'] : '',
                ),
            ));
        }
    }

    public function record_event($request) {
        global $wpdb;

        $event_type = sanitize_key($request->get_param('event_type'));
        if (!$this->validate_event_type($event_type)) {
            return new WP_Error('eacm_event_type', 'نوع رویداد مجاز نیست.', array('status' => 400));
        }

        $ip_value = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? wp_unslash($_SERVER['REMOTE_ADDR']) : '';
        $ip_address = sanitize_text_field($ip_value);
        $rate_key = 'eacm_evt_' . substr(hash_hmac('sha256', $ip_address, wp_salt('nonce')), 0, 24);
        $request_count = (int) get_transient($rate_key);
        if ($request_count >= 120) {
            return new WP_Error('eacm_rate_limit', 'تعداد درخواست بیش از حد مجاز است.', array('status' => 429));
        }
        set_transient($rate_key, $request_count + 1, 5 * MINUTE_IN_SECONDS);

        $session_id = strtolower((string) $request->get_param('session_id'));
        $page_path = $this->sanitize_page_path($request->get_param('page_path'));
        $product_id = absint($request->get_param('product_id'));
        $utm = array();
        foreach (array('utm_source', 'utm_medium', 'utm_campaign') as $key) {
            $utm[$key] = substr(sanitize_text_field((string) $request->get_param($key)), 0, 190);
        }
        $referrer_host = $this->sanitize_referrer_host($request->get_param('referrer_host'));
        $table = $wpdb->prefix . 'eacm_events';

        $inserted = $wpdb->insert($table, array(
            'event_type' => $event_type,
            'event_time' => current_time('mysql', true),
            'event_date' => current_time('Y-m-d'),
            'page_path' => $page_path,
            'product_id' => $product_id,
            'session_id' => $session_id,
            'utm_source' => $utm['utm_source'],
            'utm_medium' => $utm['utm_medium'],
            'utm_campaign' => $utm['utm_campaign'],
            'referrer_host' => $referrer_host,
        ), array('%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s'));

        if (false === $inserted) {
            return new WP_Error('eacm_event_store_failed', 'ذخیره رویداد ناموفق بود.', array('status' => 500));
        }
        return rest_ensure_response(array('success' => true));
    }

    private function attribution_cookie() {
        $cookie_value = isset($_COOKIE['eacm_attribution']) && is_string($_COOKIE['eacm_attribution'])
            ? wp_unslash($_COOKIE['eacm_attribution'])
            : '';
        if ('' === $cookie_value) { return array(); }
        $raw = rawurldecode($cookie_value);
        $data = json_decode($raw, true);
        if (!is_array($data)) { return array(); }
        $out = array();
        foreach (array('session_id', 'utm_source', 'utm_medium', 'utm_campaign', 'landing_path', 'referrer_host') as $key) {
            $value = isset($data[$key]) && is_scalar($data[$key]) ? (string) $data[$key] : '';
            $out[$key] = sanitize_text_field($value);
        }
        $out['landing_path'] = substr((string) wp_parse_url($out['landing_path'], PHP_URL_PATH), 0, 900);
        $out['session_id'] = preg_match('/^[a-f0-9]{32}$/i', $out['session_id']) ? strtolower($out['session_id']) : '';
        $out['referrer_host'] = $this->sanitize_referrer_host($out['referrer_host']);
        foreach (array('utm_source', 'utm_medium', 'utm_campaign') as $key) {
            $out[$key] = substr($out[$key], 0, 190);
        }
        return $out;
    }

    public function attach_attribution($order, $data) {
        $settings = EACM_Security::settings();
        if (empty($settings['track_attribution']) || !is_object($order)) { return; }
        $attribution = $this->attribution_cookie();
        foreach ($attribution as $key => $value) {
            if ($value !== '') { $order->update_meta_data('_eacm_' . $key, $value); }
        }
    }

    public function attach_store_api_attribution($order) {
        if (is_numeric($order)) { $order = wc_get_order($order); }
        if (!$order) { return; }
        $this->attach_attribution($order, array());
        $order->save();
    }
}
