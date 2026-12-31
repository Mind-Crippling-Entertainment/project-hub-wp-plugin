<?php
/**
 * WordPress REST API + PayPal Orders v2 Client for Project Hub Suite.
 *
 * Endpoints under /wp-json/project-hub/v1/:
 *   GET  /summary?project_id=123
 *   POST /create-order
 *   POST /capture-order
 *   POST /submit-item        (bug or feature)
 *   POST /vote-item
 *
 * @package PHS
 */

if (!defined('ABSPATH')) {
    exit;
}

class PHS_Rest_Api {

    public static function init(): void {
        add_action('rest_api_init', [__CLASS__, 'register_routes']);
    }

    public static function register_routes(): void {
        $ns = 'project-hub/v1';

        register_rest_route($ns, '/summary', [
            'methods'             => 'GET',
            'permission_callback' => '__return_true',
            'callback'            => static function (WP_REST_Request $req) {
                $pid = (int) $req->get_param('project_id');
                if (!self::is_valid_project($pid)) {
                    return new WP_REST_Response(['ok' => false, 'error' => 'Invalid project_id.'], 400);
                }
                return rest_ensure_response(PHS_Database::get_project_summary($pid));
            },
        ]);

        register_rest_route($ns, '/create-order', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => [__CLASS__, 'handle_create_order'],
        ]);

        register_rest_route($ns, '/capture-order', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => [__CLASS__, 'handle_capture_order'],
        ]);

        register_rest_route($ns, '/submit-item', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => [__CLASS__, 'handle_submit_item'],
        ]);

        register_rest_route($ns, '/vote-item', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => [__CLASS__, 'handle_vote_item'],
        ]);

        register_rest_route($ns, '/paywall/validate-code', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => [__CLASS__, 'handle_paywall_validate_code'],
        ]);

        register_rest_route($ns, '/paywall/create-order', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => [__CLASS__, 'handle_paywall_create_order'],
        ]);

        register_rest_route($ns, '/paywall/capture-order', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => [__CLASS__, 'handle_paywall_capture_order'],
        ]);

        register_rest_route($ns, '/paywall/unlock-free', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => [__CLASS__, 'handle_paywall_unlock_free'],
        ]);

        register_rest_route($ns, '/paywall/access', [
            'methods'             => ['POST', 'GET'],
            'permission_callback' => '__return_true',
            'callback'            => [__CLASS__, 'handle_paywall_access'],
        ]);

        register_rest_route($ns, '/paypal-webhook', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => [__CLASS__, 'handle_paypal_webhook'],
        ]);
    }

    private static function is_valid_project(int $project_id): bool {
        if ($project_id <= 0 || get_post_type($project_id) !== PHS_CPT) {
            return false;
        }
        $status = get_post_status($project_id);
        if ($status === 'publish') {
            return !post_password_required($project_id);
        }
        // Allow logged-in admins/editors previewing their own draft or private projects
        return current_user_can('read_post', $project_id);
    }

    public static function check_rate_limit(string $bucket, int $max_hits, int $window_seconds): bool {
        $key   = 'phs_rl_' . $bucket . '_' . substr(PHS_Database::voter_hash(), 0, 20);
        $now   = time();
        $state = get_transient($key);

        if (!is_array($state) || empty($state['exp']) || (int) $state['exp'] <= $now) {
            set_transient($key, ['hits' => 1, 'exp' => $now + $window_seconds], $window_seconds);
            return true;
        }

        $hits = (int) ($state['hits'] ?? 0);
        if ($hits >= $max_hits) {
            return false;
        }

        $ttl = max(1, (int) $state['exp'] - $now);
        set_transient($key, ['hits' => $hits + 1, 'exp' => (int) $state['exp']], $ttl);
        return true;
    }

    private static function clean_text(string $s, int $max): string {
        $c = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags($s)) ?? '');
        return function_exists('mb_substr') ? mb_substr($c, 0, $max, 'UTF-8') : substr($c, 0, $max);
    }

    private static function paypal_base(array $cfg): string {
        return (($cfg['environment'] ?? 'sandbox') === 'live')
            ? 'https://api-m.paypal.com'
            : 'https://api-m.sandbox.paypal.com';
    }

    private static function paypal_token(array $cfg) {
        $cid = trim((string) ($cfg['client_id'] ?? ''));
        $sec = trim((string) ($cfg['client_secret'] ?? ''));
        if ($cid === '' || $sec === '') {
            return new WP_Error('phs_paypal_cfg', 'PayPal API credentials are not configured.', ['status' => 503]);
        }

        $env       = (($cfg['environment'] ?? 'sandbox') === 'live') ? 'live' : 'sandbox';
        $cache_key = 'phs_pp_tok_' . md5($env . '|' . $cid);
        $cached    = get_transient($cache_key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $resp = wp_remote_post(self::paypal_base($cfg) . '/v1/oauth2/token', [
            'timeout' => 20,
            'headers' => [
                'Authorization'   => 'Basic ' . base64_encode($cid . ':' . $sec),
                'Accept'          => 'application/json',
                'Accept-Language' => 'en_US',
            ],
            'body' => 'grant_type=client_credentials',
        ]);
        if (is_wp_error($resp)) {
            error_log('[PHS] PayPal OAuth network error: ' . $resp->get_error_message());
            return new WP_Error('phs_oauth_net', 'Unable to connect to PayPal right now. Please try again.', ['status' => 502]);
        }
        $code = (int) wp_remote_retrieve_response_code($resp);
        $data = json_decode((string) wp_remote_retrieve_body($resp), true);
        if ($code < 200 || $code >= 300 || empty($data['access_token'])) {
            error_log('[PHS] PayPal OAuth HTTP ' . $code);
            return new WP_Error('phs_oauth_http', 'PayPal authentication failed. Please contact the site administrator.', ['status' => 502]);
        }

        $token = (string) $data['access_token'];
        $ttl   = max(60, min(30000, ((int) ($data['expires_in'] ?? 3600)) - 120));
        set_transient($cache_key, $token, $ttl);

        return $token;
    }

    private static function paypal_get(array $cfg, string $path) {
        $token = self::paypal_token($cfg);
        if (is_wp_error($token)) {
            return $token;
        }
        $resp = wp_remote_get(self::paypal_base($cfg) . $path, [
            'timeout' => 20,
            'headers' => [
                'Accept'        => 'application/json',
                'Authorization' => 'Bearer ' . $token,
            ],
        ]);
        if (is_wp_error($resp)) {
            error_log('[PHS] PayPal GET ' . $path . ' network error: ' . $resp->get_error_message());
            return new WP_Error('phs_paypal_net', 'Unable to reach PayPal. Please try again.', ['status' => 502]);
        }
        $code = (int) wp_remote_retrieve_response_code($resp);
        $data = json_decode((string) wp_remote_retrieve_body($resp), true);
        if ($code < 200 || $code >= 300 || !is_array($data)) {
            $msg = is_array($data) && !empty($data['message']) ? (string) $data['message'] : ('HTTP ' . $code);
            error_log('[PHS] PayPal GET ' . $path . ' failed: ' . $msg);
            return new WP_Error('phs_paypal_api', 'PayPal could not process this request. Please try again.', ['status' => 502]);
        }
        return $data;
    }

    private static function paypal_post(array $cfg, string $path, ?array $payload = null) {
        $token = self::paypal_token($cfg);
        if (is_wp_error($token)) {
            return $token;
        }
        $resp = wp_remote_post(self::paypal_base($cfg) . $path, [
            'timeout' => 25,
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $token,
            ],
            'body' => $payload !== null ? wp_json_encode($payload) : '{}',
        ]);
        if (is_wp_error($resp)) {
            error_log('[PHS] PayPal POST ' . $path . ' network error: ' . $resp->get_error_message());
            return new WP_Error('phs_paypal_net', 'Unable to reach PayPal. Please try again.', ['status' => 502]);
        }
        $code = (int) wp_remote_retrieve_response_code($resp);
        $data = json_decode((string) wp_remote_retrieve_body($resp), true);
        if ($code < 200 || $code >= 300 || !is_array($data)) {
            $msg = is_array($data) && !empty($data['message']) ? (string) $data['message'] : ('HTTP ' . $code);
            error_log('[PHS] PayPal POST ' . $path . ' failed: ' . $msg);
            return new WP_Error('phs_paypal_api', 'PayPal could not process this request. Please try again.', ['status' => 502]);
        }
        return $data;
    }

    public static function handle_create_order(WP_REST_Request $req): WP_REST_Response {
        $cfg    = phs_get_settings();
        $params = $req->get_json_params() ?: [];
        $pid    = (int) ($params['project_id'] ?? 0);
        $amount = round((float) ($params['amount'] ?? 0), 2);
        $dtype  = self::clean_text((string) ($params['donation_type'] ?? 'general'), 24);
        if (!in_array($dtype, ['general', 'bug_fix', 'feature'], true)) {
            $dtype = 'general';
        }

        if (!self::is_valid_project($pid)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Invalid project.'], 400);
        }
        if (!self::check_rate_limit('create_ord', 20, 10 * MINUTE_IN_SECONDS)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Too many checkout attempts. Please wait a few minutes.'], 429);
        }

        $min = (float) $cfg['min_amount'];
        $max = (float) $cfg['max_amount'];
        if ($amount < $min || $amount > $max) {
            return new WP_REST_Response([
                'ok'    => false,
                'error' => sprintf('Donation amount must be between %.2f and %.2f.', $min, $max),
            ], 400);
        }

        $label_map = [
            'general' => 'Project Support',
            'bug_fix' => 'Bug Fix Bounty',
            'feature' => 'Feature Sponsorship',
        ];
        $desc = sprintf('%s — %s', get_the_title($pid), $label_map[$dtype]);

        $order = self::paypal_post($cfg, '/v2/checkout/orders', [
            'intent'         => 'CAPTURE',
            'purchase_units' => [[
                'custom_id'   => sprintf('phs:%d:%s', $pid, $dtype),
                'description' => self::clean_text($desc, 120),
                'amount'      => [
                    'currency_code' => $cfg['currency'],
                    'value'         => number_format($amount, 2, '.', ''),
                ],
            ]],
            'application_context' => [
                'shipping_preference' => 'NO_SHIPPING',
                'user_action'         => 'PAY_NOW',
            ],
        ]);
        if (is_wp_error($order)) {
            return new WP_REST_Response(['ok' => false, 'error' => $order->get_error_message()], 502);
        }
        if (empty($order['id'])) {
            return new WP_REST_Response(['ok' => false, 'error' => 'PayPal did not return an order ID.'], 502);
        }

        // Bind this PayPal order ID to the originating project, amount, currency & donation type server-side
        set_transient('phs_ord_' . $order['id'], [
            'project_id'    => $pid,
            'donation_type' => $dtype,
            'amount'        => $amount,
            'currency'      => strtoupper((string) $cfg['currency']),
        ], 2 * HOUR_IN_SECONDS);

        return new WP_REST_Response(['ok' => true, 'order_id' => $order['id']], 200);
    }

    public static function handle_capture_order(WP_REST_Request $req): WP_REST_Response {
        $cfg     = phs_get_settings();
        $params  = $req->get_json_params() ?: [];
        $pid     = (int) ($params['project_id'] ?? 0);
        $orderId = self::clean_text((string) ($params['order_id'] ?? ''), 64);

        if (!self::is_valid_project($pid) || $orderId === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $orderId)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Invalid project or PayPal order ID.'], 400);
        }
        if (!self::check_rate_limit('cap_ord', 20, 10 * MINUTE_IN_SECONDS)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Too many checkout attempts. Please wait a few minutes.'], 429);
        }

        // Require server-side order binding transient BEFORE calling PayPal
        $bound = get_transient('phs_ord_' . $orderId);
        if (!is_array($bound) || (int) ($bound['project_id'] ?? 0) !== $pid) {
            return new WP_REST_Response(['ok' => false, 'error' => 'PayPal order session expired or does not match this project.'], 400);
        }

        // Verify order details with PayPal BEFORE capturing payment
        $order_info = self::paypal_get($cfg, '/v2/checkout/orders/' . rawurlencode($orderId));
        if (is_wp_error($order_info)) {
            return new WP_REST_Response(['ok' => false, 'error' => $order_info->get_error_message()], 502);
        }
        $expected_prefix = sprintf('phs:%d:', $pid);
        $pre_custom_id   = (string) ($order_info['purchase_units'][0]['custom_id'] ?? '');
        if (!str_starts_with($pre_custom_id, $expected_prefix)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'PayPal order does not belong to this project.'], 400);
        }
        $pre_currency = strtoupper((string) ($order_info['purchase_units'][0]['amount']['currency_code'] ?? ''));
        $pre_amount   = round((float) ($order_info['purchase_units'][0]['amount']['value'] ?? 0), 2);
        if ($pre_currency !== strtoupper((string) ($bound['currency'] ?? $cfg['currency'])) || abs($pre_amount - (float) ($bound['amount'] ?? 0)) > 0.01) {
            return new WP_REST_Response(['ok' => false, 'error' => 'PayPal order amount or currency does not match.'], 400);
        }

        $captured = self::paypal_post($cfg, '/v2/checkout/orders/' . rawurlencode($orderId) . '/capture');
        if (is_wp_error($captured)) {
            return new WP_REST_Response(['ok' => false, 'error' => $captured->get_error_message()], 502);
        }
        if (($captured['status'] ?? '') !== 'COMPLETED') {
            return new WP_REST_Response(['ok' => false, 'error' => 'PayPal capture status: ' . ($captured['status'] ?? 'UNKNOWN')], 400);
        }

        delete_transient('phs_ord_' . $orderId);

        $capObj = $captured['purchase_units'][0]['payments']['captures'][0] ?? null;
        if (!is_array($capObj) || empty($capObj['id'])) {
            return new WP_REST_Response(['ok' => false, 'error' => 'PayPal capture details missing.'], 502);
        }

        // A COMPLETED order can still hold a PENDING or DECLINED capture
        $cap_status = (string) ($capObj['status'] ?? '');
        if ($cap_status !== 'COMPLETED') {
            error_log('[PHS] Donation capture ' . $capObj['id'] . ' (order ' . $orderId . ') not settled: ' . $cap_status);
            $msg = $cap_status === 'PENDING' ? 'Your payment has not cleared yet. Please do not pay again. Contact support with your PayPal receipt.' : 'PayPal did not complete this payment.';
            return new WP_REST_Response(['ok' => false, 'error' => $msg], 402);
        }

        // Verify PayPal custom_id binds this order to this project (guards against expired transients & cross-project replay)
        $custom_id       = (string) ($capObj['custom_id'] ?? ($captured['purchase_units'][0]['custom_id'] ?? ''));
        $expected_prefix = sprintf('phs:%d:', $pid);
        if ($custom_id !== '' && !str_starts_with($custom_id, $expected_prefix)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'PayPal order does not belong to this project.'], 400);
        }
        if (!is_array($bound) && !str_starts_with($custom_id, $expected_prefix)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'PayPal order session expired or could not be verified.'], 400);
        }

        $amount   = round((float) ($capObj['amount']['value'] ?? 0), 2);
        $currency = strtoupper((string) ($capObj['amount']['currency_code'] ?? $cfg['currency']));
        $capId    = (string) $capObj['id'];
        $email    = sanitize_email((string) ($captured['payer']['email_address'] ?? ''));

        $isAnon      = !empty($params['is_anonymous']);
        $displayName = $isAnon ? 'Anonymous' : self::clean_text((string) ($params['display_name'] ?? ''), 48);
        if ($displayName === '') {
            $isAnon      = true;
            $displayName = 'Anonymous';
        }
        $dtype = is_array($bound) && !empty($bound['donation_type'])
            ? (string) $bound['donation_type']
            : self::clean_text((string) ($params['donation_type'] ?? 'general'), 24);
        if (!in_array($dtype, ['general', 'bug_fix', 'feature'], true)) {
            $dtype = 'general';
        }
        $itemId = !empty($params['tracker_item_id']) && (int) $params['tracker_item_id'] > 0 ? (int) $params['tracker_item_id'] : null;
        if ($itemId !== null && !PHS_Database::tracker_item_belongs_to_project($itemId, $pid)) {
            $itemId = null;
        }
        $message = self::clean_text((string) ($params['message'] ?? ''), 240);

        PHS_Database::record_donation([
            'project_id'        => $pid,
            'paypal_order_id'   => $orderId,
            'paypal_capture_id' => $capId,
            'donation_type'     => $dtype,
            'tracker_item_id'   => $itemId,
            'display_name'      => $displayName,
            'is_anonymous'      => $isAnon,
            'payer_email'       => $isAnon ? '' : $email,
            'amount'            => $amount,
            'currency'          => $currency,
            'message'           => $message,
        ]);

        return new WP_REST_Response([
            'ok'           => true,
            'capture_id'   => $capId,
            'amount'       => $amount,
            'currency'     => $currency,
            'display_name' => $displayName,
            'is_anonymous' => $isAnon,
            'summary'      => PHS_Database::get_project_summary($pid),
        ], 200);
    }

    public static function handle_submit_item(WP_REST_Request $req): WP_REST_Response {
        $params = $req->get_json_params() ?: [];
        if (!empty($params['website'])) {
            return new WP_REST_Response(['ok' => true, 'id' => 0], 200);
        }

        $pid      = (int) ($params['project_id'] ?? 0);
        $type     = ($params['item_type'] ?? 'feature') === 'bug' ? 'bug' : 'feature';
        $title    = self::clean_text((string) ($params['title'] ?? ''), 120);
        $desc     = self::clean_text((string) ($params['description'] ?? ''), 1200);
        $category = self::clean_text((string) ($params['category'] ?? 'General'), 48) ?: 'General';
        $priority = self::clean_text((string) ($params['priority'] ?? 'Normal'), 16);
        if (!in_array($priority, ['Low', 'Normal', 'High', 'Critical'], true)) {
            $priority = 'Normal';
        }
        $anon   = !empty($params['is_anonymous']);
        $author = $anon ? 'Anonymous' : self::clean_text((string) ($params['author_name'] ?? ''), 48);
        if ($author === '') {
            $author = 'Anonymous';
        }

        if (!self::is_valid_project($pid)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Invalid project.'], 400);
        }
        if (!self::check_rate_limit('submit', 5, 10 * MINUTE_IN_SECONDS)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Too many submissions. Please wait a few minutes and try again.'], 429);
        }
        if (strlen($title) < 4 || strlen($desc) < 8) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Please enter a descriptive title and details.'], 400);
        }

        $id = PHS_Database::add_tracker_item([
            'project_id'   => $pid,
            'item_type'    => $type,
            'title'        => $title,
            'category'     => $category,
            'priority'     => $priority,
            'description'  => $desc,
            'author_name'  => $author,
            'is_anonymous' => $anon,
        ]);

        return new WP_REST_Response([
            'ok'      => true,
            'id'      => $id,
            'summary' => PHS_Database::get_project_summary($pid),
        ], 200);
    }

    public static function handle_vote_item(WP_REST_Request $req): WP_REST_Response {
        $params = $req->get_json_params() ?: [];
        $pid    = (int) ($params['project_id'] ?? 0);
        $itemId = (int) ($params['item_id'] ?? 0);
        if (!self::is_valid_project($pid) || $itemId <= 0) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Invalid item.'], 400);
        }
        if (!self::check_rate_limit('vote', 30, 10 * MINUTE_IN_SECONDS)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Too many vote requests. Please wait a moment.'], 429);
        }
        $res = PHS_Database::vote_tracker_item($itemId, $pid);
        return new WP_REST_Response(array_merge([
            'ok'      => true,
            'summary' => PHS_Database::get_project_summary($pid),
        ], $res), 200);
    }

    /* -------------------------------------------------------------------------
     * Paywall Checkout, Discount Validation & Download Unlock Endpoints
     * ---------------------------------------------------------------------- */

    public static function handle_paywall_validate_code(WP_REST_Request $req): WP_REST_Response {
        $params = $req->get_json_params() ?: [];
        $pid    = (int) ($params['project_id'] ?? 0);
        if (!self::is_valid_project($pid)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Invalid project.'], 400);
        }
        if (!self::check_rate_limit('pw_code', 30, 10 * MINUTE_IN_SECONDS)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Too many code attempts. Please wait a few minutes.'], 429);
        }

        $custom = isset($params['custom_amount']) && $params['custom_amount'] !== '' && $params['custom_amount'] !== null
            ? round((float) $params['custom_amount'], 2)
            : null;
        $code   = self::clean_text((string) ($params['code'] ?? ''), 64);

        $calc = PHS_Paywall::calculate_checkout($pid, $custom, $code);
        return new WP_REST_Response($calc, $calc['ok'] ? 200 : 400);
    }

    public static function handle_paywall_create_order(WP_REST_Request $req): WP_REST_Response {
        $cfg    = phs_get_settings();
        $params = $req->get_json_params() ?: [];
        $pid    = (int) ($params['project_id'] ?? 0);
        if (!self::is_valid_project($pid)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Invalid project.'], 400);
        }
        if (!self::check_rate_limit('pw_ord', 20, 10 * MINUTE_IN_SECONDS)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Too many checkout attempts. Please wait a few minutes.'], 429);
        }

        $custom = isset($params['custom_amount']) && $params['custom_amount'] !== '' && $params['custom_amount'] !== null
            ? round((float) $params['custom_amount'], 2)
            : null;
        $code   = self::clean_text((string) ($params['discount_code'] ?? ''), 64);

        $calc = PHS_Paywall::calculate_checkout($pid, $custom, $code);
        if (!$calc['ok']) {
            return new WP_REST_Response($calc, 400);
        }
        if (!empty($calc['is_free'])) {
            return new WP_REST_Response([
                'ok'      => false,
                'is_free' => true,
                'error'   => 'This download is free — use the Unlock Free Download button.',
            ], 400);
        }

        $final = round((float) $calc['final_amount'], 2);
        if ($final < 0.01) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Invalid payment amount.'], 400);
        }

        $desc = sprintf('%s — Download Access', get_the_title($pid));
        if (!empty($calc['discount_code'])) {
            $desc .= ' (Code: ' . $calc['discount_code'] . ')';
        }

        $order = self::paypal_post($cfg, '/v2/checkout/orders', [
            'intent'         => 'CAPTURE',
            'purchase_units' => [[
                'custom_id'   => sprintf('phs_dl:%d', $pid),
                'description' => self::clean_text($desc, 120),
                'amount'      => [
                    'currency_code' => $calc['currency'],
                    'value'         => number_format($final, 2, '.', ''),
                ],
            ]],
            'application_context' => [
                'shipping_preference' => 'NO_SHIPPING',
                'user_action'         => 'PAY_NOW',
            ],
        ]);
        if (is_wp_error($order)) {
            return new WP_REST_Response(['ok' => false, 'error' => $order->get_error_message()], 502);
        }
        if (empty($order['id'])) {
            return new WP_REST_Response(['ok' => false, 'error' => 'PayPal did not return an order ID.'], 502);
        }

        $claim_secret = bin2hex(random_bytes(16));

        set_transient('phs_dl_ord_' . $order['id'], [
            'project_id'       => $pid,
            'pricing_mode'     => $calc['mode'],
            'base_price'       => $calc['base_price'],
            'sale_applied'     => !empty($calc['sale_active']) ? 1 : 0,
            'discount_code_id' => $calc['discount_code_id'],
            'discount_code'    => $calc['discount_code'],
            'discount_amount'  => $calc['discount_amount'],
            'final_amount'     => $final,
            'currency'         => $calc['currency'],
            'claim_hash'       => hash('sha256', $claim_secret),
        ], 2 * HOUR_IN_SECONDS);

        return new WP_REST_Response([
            'ok'           => true,
            'order_id'     => $order['id'],
            'claim_secret' => $claim_secret,
        ], 200);
    }

    public static function handle_paywall_capture_order(WP_REST_Request $req): WP_REST_Response {
        global $wpdb;
        $cfg         = phs_get_settings();
        $params      = $req->get_json_params() ?: [];
        $pid         = (int) ($params['project_id'] ?? 0);
        $orderId     = self::clean_text((string) ($params['order_id'] ?? ''), 64);
        $claimSecret = sanitize_text_field((string) ($params['claim_secret'] ?? ''));

        if (!self::is_valid_project($pid) || $orderId === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $orderId)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Invalid project or PayPal order ID.'], 400);
        }
        if (!self::check_rate_limit('pw_cap', 20, 10 * MINUTE_IN_SECONDS)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Too many checkout attempts. Please wait a few minutes.'], 429);
        }

        // Idempotent replay protection: only return the unlock payload to the browser that holds the original claim_secret
        $existing = PHS_Database::get_unlock_by_order_id($orderId);
        if ($existing) {
            if ((int) $existing['project_id'] !== $pid) {
                return new WP_REST_Response(['ok' => false, 'error' => 'PayPal order does not match this project.'], 400);
            }
            if (!empty($existing['revoked_at'])) {
                return new WP_REST_Response(['ok' => false, 'error' => 'This download access has been revoked.'], 403);
            }
            if (!empty($existing['expires_at']) && (string) $existing['expires_at'] <= current_time('mysql', true)) {
                return new WP_REST_Response(['ok' => false, 'error' => 'This download access has expired.'], 410);
            }
            $saved_claim_hash = (string) get_transient('phs_dl_claim_' . $orderId);
            if ($saved_claim_hash === '' || $claimSecret === '' || !hash_equals($saved_claim_hash, hash('sha256', $claimSecret))) {
                return new WP_REST_Response(['ok' => false, 'error' => 'This order has already been claimed.'], 409);
            }
            $payload = PHS_Paywall::build_unlock_payload($pid, (string) $existing['unlock_token'], $existing['expires_at'] ?? null, $existing);
            return new WP_REST_Response(array_merge([
                'ok'       => true,
                'amount'   => (float) $existing['final_amount'],
                'currency' => (string) $existing['currency'],
            ], $payload), 200);
        }

        // Atomic MySQL advisory lock (auto-released on connection close) to prevent concurrent double-capture
        $lock_name = 'phs_dl_' . md5($orderId);
        $got_lock  = (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock_name));
        if ($got_lock !== 1) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Order capture is already in progress. Please wait a moment.'], 409);
        }

        $discount_reserved_id = 0;

        try {
            $bound = get_transient('phs_dl_ord_' . $orderId);
            if (!is_array($bound) || (int) ($bound['project_id'] ?? 0) !== $pid) {
                return new WP_REST_Response(['ok' => false, 'error' => 'PayPal download order session expired or does not match this project.'], 400);
            }

            // Re-check limited-time cutoff BEFORE verifying, reserving discount or capturing payment
            if (PHS_Paywall::is_fixed_offer_expired(PHS_Paywall::get_config($pid))) {
                return new WP_REST_Response([
                    'ok'    => false,
                    'error' => 'This limited-time download has ended. You have not been charged.',
                ], 410);
            }

            // Verify order custom_id, currency, and amount with PayPal BEFORE reserving discount or capturing
            $order_info = self::paypal_get($cfg, '/v2/checkout/orders/' . rawurlencode($orderId));
            if (is_wp_error($order_info)) {
                return new WP_REST_Response(['ok' => false, 'error' => $order_info->get_error_message()], 502);
            }
            $expected_id   = sprintf('phs_dl:%d', $pid);
            $pre_custom_id = (string) ($order_info['purchase_units'][0]['custom_id'] ?? '');
            $pre_currency  = strtoupper((string) ($order_info['purchase_units'][0]['amount']['currency_code'] ?? ''));
            $pre_amount    = round((float) ($order_info['purchase_units'][0]['amount']['value'] ?? 0), 2);
            if ($pre_custom_id !== $expected_id) {
                return new WP_REST_Response(['ok' => false, 'error' => 'PayPal order does not belong to this project. You have not been charged.'], 400);
            }
            if ($pre_currency !== strtoupper((string) $bound['currency']) || ($pre_amount + 0.001) < (float) $bound['final_amount']) {
                return new WP_REST_Response(['ok' => false, 'error' => 'PayPal order amount or currency did not match the checkout total. You have not been charged.'], 400);
            }

            // Atomically reserve/redeem limited-use discount code BEFORE capturing payment
            if (!empty($bound['discount_code_id'])) {
                $disc_id = (int) $bound['discount_code_id'];
                if (!PHS_Database::redeem_discount_code($disc_id)) {
                    return new WP_REST_Response([
                        'ok'    => false,
                        'error' => 'This discount code is no longer available or has reached its maximum uses. You have not been charged.',
                    ], 409);
                }
                $discount_reserved_id = $disc_id;
            }

            $captured = self::paypal_post($cfg, '/v2/checkout/orders/' . rawurlencode($orderId) . '/capture');
            if (is_wp_error($captured)) {
                if ($discount_reserved_id > 0) {
                    PHS_Database::release_discount_code($discount_reserved_id);
                }
                return new WP_REST_Response(['ok' => false, 'error' => $captured->get_error_message()], 502);
            }
            if (($captured['status'] ?? '') !== 'COMPLETED') {
                if ($discount_reserved_id > 0) {
                    PHS_Database::release_discount_code($discount_reserved_id);
                }
                return new WP_REST_Response(['ok' => false, 'error' => 'PayPal payment was not completed.'], 400);
            }

            $capObj = $captured['purchase_units'][0]['payments']['captures'][0] ?? null;
            if (!is_array($capObj) || empty($capObj['id'])) {
                if ($discount_reserved_id > 0) {
                    PHS_Database::release_discount_code($discount_reserved_id);
                }
                return new WP_REST_Response(['ok' => false, 'error' => 'PayPal capture details missing.'], 502);
            }

            // A COMPLETED order can still hold a PENDING or DECLINED capture
            $cap_status = (string) ($capObj['status'] ?? '');
            if ($cap_status !== 'COMPLETED') {
                error_log('[PHS] Download capture ' . $capObj['id'] . ' (order ' . $orderId . ') not settled: ' . $cap_status);
                // Keep the discount use reserved while a payment is still pending
                if ($cap_status !== 'PENDING' && $discount_reserved_id > 0) {
                    PHS_Database::release_discount_code($discount_reserved_id);
                }
                $msg = $cap_status === 'PENDING' ? 'Your payment has not cleared yet. Please do not pay again. Contact support with your PayPal receipt.' : 'PayPal did not complete this payment.';
                return new WP_REST_Response(['ok' => false, 'error' => $msg], 402);
            }

            $amount    = round((float) ($capObj['amount']['value'] ?? 0), 2);
            $currency  = strtoupper((string) ($capObj['amount']['currency_code'] ?? ''));
            $custom_id = (string) ($capObj['custom_id'] ?? ($captured['purchase_units'][0]['custom_id'] ?? ''));

            if ($custom_id !== '' && $custom_id !== $expected_id) {
                return new WP_REST_Response(['ok' => false, 'error' => 'PayPal order does not belong to this project.'], 400);
            }
            if ($currency !== strtoupper((string) $bound['currency']) || ($amount + 0.001) < (float) $bound['final_amount']) {
                return new WP_REST_Response(['ok' => false, 'error' => 'Captured PayPal amount or currency did not match the checkout total.'], 400);
            }

            if (!empty($bound['claim_hash'])) {
                set_transient('phs_dl_claim_' . $orderId, (string) $bound['claim_hash'], 15 * MINUTE_IN_SECONDS);
            }
            delete_transient('phs_dl_ord_' . $orderId);

            $capId      = (string) $capObj['id'];
            $email      = sanitize_email((string) ($captured['payer']['email_address'] ?? ''));
            $payerGiven = (string) ($captured['payer']['name']['given_name'] ?? '');
            $payerSur   = (string) ($captured['payer']['name']['surname'] ?? '');
            $buyerName  = self::clean_text(trim($payerGiven . ' ' . $payerSur), 64);

            $token = PHS_Database::record_download_unlock([
                'project_id'        => $pid,
                'paypal_order_id'   => $orderId,
                'paypal_capture_id' => $capId,
                'pricing_mode'      => (string) ($bound['pricing_mode'] ?? 'fixed'),
                'base_price'        => (float) ($bound['base_price'] ?? $amount),
                'sale_applied'      => !empty($bound['sale_applied']),
                'discount_code_id'  => $bound['discount_code_id'] ?? null,
                'discount_code'     => (string) ($bound['discount_code'] ?? ''),
                'discount_amount'   => (float) ($bound['discount_amount'] ?? 0),
                'final_amount'      => $amount,
                'currency'          => $currency,
                'buyer_email'       => $email,
                'buyer_name'        => $buyerName,
            ]);

            if ($token === '') {
                return new WP_REST_Response(['ok' => false, 'error' => 'Payment succeeded, but unlock record could not be saved. Please contact support with your PayPal receipt.'], 500);
            }

            $unlock_row = PHS_Database::get_valid_unlock($pid, $token);
            $payload    = PHS_Paywall::build_unlock_payload($pid, $token, $unlock_row['expires_at'] ?? null, $unlock_row);

            return new WP_REST_Response(array_merge([
                'ok'       => true,
                'amount'   => $amount,
                'currency' => $currency,
            ], $payload), 200);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
        }
    }

    public static function handle_paywall_unlock_free(WP_REST_Request $req): WP_REST_Response {
        $params = $req->get_json_params() ?: [];
        $pid    = (int) ($params['project_id'] ?? 0);
        if (!self::is_valid_project($pid)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Invalid project.'], 400);
        }
        if (!self::check_rate_limit('pw_free', 15, 10 * MINUTE_IN_SECONDS)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Too many unlock attempts. Please wait a few minutes.'], 429);
        }

        $custom = isset($params['custom_amount']) && $params['custom_amount'] !== '' && $params['custom_amount'] !== null
            ? round((float) $params['custom_amount'], 2)
            : null;
        $code   = self::clean_text((string) ($params['discount_code'] ?? ''), 64);

        $calc = PHS_Paywall::calculate_checkout($pid, $custom, $code);
        if (!$calc['ok']) {
            return new WP_REST_Response($calc, 400);
        }
        if (empty($calc['is_free'])) {
            return new WP_REST_Response([
                'ok'    => false,
                'error' => 'Payment is required to unlock this download.',
            ], 400);
        }

        $redeemed_id = 0;
        if (!empty($calc['discount_applied']) && !empty($calc['discount_code_id'])) {
            $disc_id = (int) $calc['discount_code_id'];
            if (!PHS_Database::redeem_discount_code($disc_id)) {
                return new WP_REST_Response([
                    'ok'    => false,
                    'error' => 'This discount code is no longer available or has reached its maximum uses.',
                ], 409);
            }
            $redeemed_id = $disc_id;
        }

        $token = PHS_Database::record_download_unlock([
            'project_id'        => $pid,
            'paypal_order_id'   => '',
            'paypal_capture_id' => '',
            'pricing_mode'      => $calc['mode'],
            'base_price'        => $calc['base_price'],
            'sale_applied'      => !empty($calc['sale_active']),
            'discount_code_id'  => $calc['discount_code_id'],
            'discount_code'     => $calc['discount_code'],
            'discount_amount'   => $calc['discount_amount'],
            'final_amount'      => 0.00,
            'currency'          => $calc['currency'],
            'buyer_email'       => '',
            'buyer_name'        => is_user_logged_in() ? wp_get_current_user()->display_name : 'Guest',
        ]);

        if ($token === '') {
            if ($redeemed_id > 0) {
                PHS_Database::release_discount_code($redeemed_id);
            }
            return new WP_REST_Response(['ok' => false, 'error' => 'Could not create download unlock. Please try again.'], 500);
        }

        $unlock_row = PHS_Database::get_valid_unlock($pid, $token);
        $payload    = PHS_Paywall::build_unlock_payload($pid, $token, $unlock_row['expires_at'] ?? null, $unlock_row);

        return new WP_REST_Response(array_merge([
            'ok'       => true,
            'amount'   => 0.00,
            'currency' => $calc['currency'],
        ], $payload), 200);
    }

    public static function handle_paywall_access(WP_REST_Request $req): WP_REST_Response {
        $json  = $req->get_json_params();
        $pid   = is_array($json) && isset($json['project_id']) ? (int) $json['project_id'] : (int) $req->get_param('project_id');
        $token = sanitize_text_field((string) (is_array($json) && isset($json['token']) ? $json['token'] : $req->get_param('token')));

        if (!self::is_valid_project($pid)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Invalid project.'], 400);
        }
        if (!self::check_rate_limit('pw_acc', 60, 10 * MINUTE_IN_SECONDS)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Too many requests. Please wait a moment.'], 429);
        }

        $row = PHS_Database::get_valid_unlock($pid, $token);
        if (!$row) {
            return new WP_REST_Response(['ok' => true, 'unlocked' => false], 200);
        }

        $payload = PHS_Paywall::build_unlock_payload($pid, $token, $row['expires_at'] ?? null, $row);
        $resp    = new WP_REST_Response(array_merge(['ok' => true], $payload), 200);
        $resp->header('Cache-Control', 'no-store, private');
        return $resp;
    }

    /* -------------------------------------------------------------------------
     * PayPal Webhooks (Refund & Chargeback Access Revocation)
     * ---------------------------------------------------------------------- */

    public static function handle_paypal_webhook(WP_REST_Request $req): WP_REST_Response {
        $cfg        = phs_get_settings();
        $webhook_id = trim((string) ($cfg['webhook_id'] ?? ''));
        if ($webhook_id === '') {
            return new WP_REST_Response(['ok' => false, 'error' => 'Webhook ID not configured.'], 503);
        }

        $auth_algo         = trim((string) $req->get_header('paypal-auth-algo'));
        $cert_url          = trim((string) $req->get_header('paypal-cert-url'));
        $transmission_id   = trim((string) $req->get_header('paypal-transmission-id'));
        $transmission_sig  = trim((string) $req->get_header('paypal-transmission-sig'));
        $transmission_time = trim((string) $req->get_header('paypal-transmission-time'));

        if ($auth_algo === '' || $cert_url === '' || $transmission_id === '' || $transmission_sig === '' || $transmission_time === '') {
            return new WP_REST_Response(['ok' => false, 'error' => 'Missing PayPal signature headers.'], 400);
        }

        $raw_body  = (string) $req->get_body();
        $event_obj = json_decode($raw_body);
        $event     = json_decode($raw_body, true);
        if (!is_object($event_obj) || !is_array($event) || empty($event['event_type'])) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Invalid webhook payload.'], 400);
        }

        $verify = self::paypal_post($cfg, '/v1/notifications/verify-webhook-signature', [
            'auth_algo'         => $auth_algo,
            'cert_url'          => $cert_url,
            'transmission_id'   => $transmission_id,
            'transmission_sig'  => $transmission_sig,
            'transmission_time' => $transmission_time,
            'webhook_id'        => $webhook_id,
            'webhook_event'     => $event_obj,
        ]);

        if (is_wp_error($verify)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Webhook verification failed.'], 502);
        }
        if (strtoupper((string) ($verify['verification_status'] ?? '')) !== 'SUCCESS') {
            error_log('[PHS] PayPal webhook signature verification failed for event ' . (string) ($event['id'] ?? 'unknown'));
            return new WP_REST_Response(['ok' => false, 'error' => 'Invalid webhook signature.'], 400);
        }

        $event_type = (string) $event['event_type'];
        $resource   = is_array($event['resource'] ?? null) ? $event['resource'] : [];

        if ($event_type === 'PAYMENT.CAPTURE.REFUNDED' || $event_type === 'PAYMENT.CAPTURE.REVERSED') {
            $capture_id = '';
            if (is_array($resource['links'] ?? null)) {
                foreach ($resource['links'] as $lnk) {
                    if (($lnk['rel'] ?? '') === 'up' && !empty($lnk['href']) && preg_match('#/captures/([A-Za-z0-9_-]+)#', (string) $lnk['href'], $m)) {
                        $capture_id = $m[1];
                        break;
                    }
                }
            }
            if ($capture_id === '' && !empty($resource['id'])) {
                $capture_id = (string) $resource['id'];
            }
            if ($capture_id !== '') {
                $revoked = PHS_Database::revoke_unlock_by_capture_id($capture_id);
                error_log(sprintf('[PHS] PayPal %s for capture %s — revoked %d unlock(s).', $event_type, $capture_id, $revoked));
            }
        } elseif ($event_type === 'PAYMENT.CAPTURE.COMPLETED') {
            $capture_id = (string) ($resource['id'] ?? '');
            error_log('[PHS] PayPal PAYMENT.CAPTURE.COMPLETED received for capture ' . $capture_id);
        }

        return new WP_REST_Response(['ok' => true], 200);
    }
}
