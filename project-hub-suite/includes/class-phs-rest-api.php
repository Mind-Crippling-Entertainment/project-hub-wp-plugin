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
    }

    private static function is_valid_project(int $project_id): bool {
        return $project_id > 0
            && get_post_type($project_id) === PHS_CPT
            && get_post_status($project_id) === 'publish';
    }

    private static function check_rate_limit(string $bucket, int $max_hits, int $window_seconds): bool {
        $key  = 'phs_rl_' . $bucket . '_' . substr(PHS_Database::voter_hash(), 0, 20);
        $hits = (int) get_transient($key);
        if ($hits >= $max_hits) {
            return false;
        }
        set_transient($key, $hits + 1, $window_seconds);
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
            return new WP_Error('phs_paypal_cfg', 'PayPal API credentials are not configured in Project Hub -> Settings.', ['status' => 503]);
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
            return new WP_Error('phs_oauth_net', 'PayPal OAuth failed: ' . $resp->get_error_message(), ['status' => 502]);
        }
        $code = (int) wp_remote_retrieve_response_code($resp);
        $data = json_decode((string) wp_remote_retrieve_body($resp), true);
        if ($code < 200 || $code >= 300 || empty($data['access_token'])) {
            return new WP_Error('phs_oauth_http', 'PayPal OAuth failed (HTTP ' . $code . ').', ['status' => 502]);
        }
        return (string) $data['access_token'];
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
            return new WP_Error('phs_paypal_net', 'PayPal network error: ' . $resp->get_error_message(), ['status' => 502]);
        }
        $code = (int) wp_remote_retrieve_response_code($resp);
        $data = json_decode((string) wp_remote_retrieve_body($resp), true);
        if ($code < 200 || $code >= 300 || !is_array($data)) {
            $msg = is_array($data) && !empty($data['message']) ? $data['message'] : ('HTTP ' . $code);
            return new WP_Error('phs_paypal_api', 'PayPal API error: ' . $msg, ['status' => 502]);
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

        // Bind this PayPal order ID to the originating project & donation type server-side
        set_transient('phs_ord_' . $order['id'], [
            'project_id'    => $pid,
            'donation_type' => $dtype,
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

        // Verify order belongs to this project if our transient is still present
        $bound = get_transient('phs_ord_' . $orderId);
        if (is_array($bound) && (int) ($bound['project_id'] ?? 0) !== $pid) {
            return new WP_REST_Response(['ok' => false, 'error' => 'PayPal order does not match this project.'], 400);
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
}
