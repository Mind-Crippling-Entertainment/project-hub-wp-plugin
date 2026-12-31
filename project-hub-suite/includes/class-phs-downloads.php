<?php
/**
 * Signed, short-lived download links and gated manifest proxy for paywalled projects.
 *
 * The real download / manifest URLs are never sent to the browser. Unlocked visitors receive
 * HMAC-signed links to /wp-json/project-hub/v1/download and /manifest that expire after a few
 * hours and are re-validated against the unlock record on every request (so expired, refunded
 * or revoked unlocks stop working).
 *
 * Files stored inside the WordPress uploads directory (recommended: uploads/phs-protected/, which is
 * created with a deny-all .htaccess) are streamed through PHP so their location is never revealed.
 * Remote files (CDN, R2, S3, GitHub, ...) are 302-redirected; use the `phs_download_redirect_url`
 * filter to return a presigned, short-lived URL for those.
 *
 * @package PHS
 */

if (!defined('ABSPATH')) {
    exit;
}

class PHS_Downloads {

    private const LINK_TTL     = 21600;   // Signed link lifetime: 6 hours
    private const MANIFEST_TTL = 300;     // Upstream manifest cache: 5 minutes
    private const ASSET_TTL    = 43200;   // Manifest asset map lifetime (must exceed LINK_TTL)
    private const MAX_MANIFEST = 2097152; // 2 MB upstream manifest size cap
    private const MAX_ASSETS   = 2000;
    private const URL_KEYS     = ['installer_download_url', 'full_download_url', 'portable_download_url', 'download_url', 'url', 'file'];

    public static function init(): void {
        add_action('rest_api_init', [__CLASS__, 'register_routes']);
    }

    public static function register_routes(): void {
        $ns = 'project-hub/v1';

        register_rest_route($ns, '/download', [
            'methods'             => 'GET',
            'permission_callback' => '__return_true',
            'callback'            => [__CLASS__, 'handle_download'],
        ]);

        register_rest_route($ns, '/manifest', [
            'methods'             => 'GET',
            'permission_callback' => '__return_true',
            'callback'            => [__CLASS__, 'handle_manifest'],
        ]);
    }

    /* -------------------------------------------------------------------------
     * Protected storage directory
     * ---------------------------------------------------------------------- */

    public static function protected_dir(): string {
        $up = wp_upload_dir(null, false);
        return trailingslashit((string) $up['basedir']) . 'phs-protected';
    }

    /**
     * Create uploads/phs-protected/ with deny-all rules (Apache). Nginx users must add an equivalent `deny all;` location.
     */
    public static function ensure_protected_dir(): void {
        $dir = self::protected_dir();
        if (!wp_mkdir_p($dir)) {
            return;
        }
        $htaccess = $dir . '/.htaccess';
        if (!file_exists($htaccess)) {
            @file_put_contents(
                $htaccess,
                "# Project Hub Suite: block direct access. Files are served only via the signed download endpoint.\n"
                . "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n"
            );
        }
        $index = $dir . '/index.php';
        if (!file_exists($index)) {
            @file_put_contents($index, "<?php\n// Silence is golden.\n");
        }
    }

    /* -------------------------------------------------------------------------
     * Link signing
     * ---------------------------------------------------------------------- */

    private static function sign(string $route, int $pid, int $unlock_id, string $asset, int $exp): string {
        return hash_hmac(
            'sha256',
            implode('|', [$route, $pid, $unlock_id, $asset, $exp]),
            wp_salt('auth') . '|phs_dl_v1'
        );
    }

    private static function link_expiry(?string $unlock_expires_at): int {
        $exp = time() + self::LINK_TTL;
        if (!empty($unlock_expires_at)) {
            $until = strtotime($unlock_expires_at . ' UTC');
            if ($until !== false) {
                $exp = min($exp, $until);
            }
        }
        return $exp;
    }

    public static function signed_url(string $route, int $pid, array $unlock, string $asset): string {
        $uid  = (int) $unlock['id'];
        $exp  = self::link_expiry($unlock['expires_at'] ?? null);
        $args = [
            'project_id' => $pid,
            'unlock_id'  => $uid,
            'asset'      => $asset,
            'exp'        => $exp,
            'sig'        => self::sign($route, $pid, $uid, $asset, $exp),
        ];
        // Allow logged-in admins/editors to preview non-published (draft/private) projects via direct links
        if (get_post_status($pid) !== 'publish' && is_user_logged_in()) {
            $args['_wpnonce'] = wp_create_nonce('wp_rest');
        }
        return add_query_arg($args, rest_url('project-hub/v1/' . $route));
    }

    /**
     * Signed links returned to the browser after a verified unlock (replaces the raw URLs).
     */
    public static function build_links(int $pid, array $unlock, array $cfg): array {
        $links = ['download_url' => '', 'manifest_url' => ''];
        if ((string) ($cfg['download_url'] ?? '') !== '') {
            $links['download_url'] = self::signed_url('download', $pid, $unlock, 'main');
        }
        $manifest = (string) get_post_meta($pid, '_phs_manifest_url', true);
        if (!empty($cfg['gate_manifest']) && $manifest !== '') {
            $links['manifest_url'] = self::signed_url('manifest', $pid, $unlock, 'manifest');
        }
        return $links;
    }

    private static function verify_request(WP_REST_Request $req, string $route): ?array {
        $pid   = (int) $req->get_param('project_id');
        $uid   = (int) $req->get_param('unlock_id');
        $asset = (string) $req->get_param('asset');
        $exp   = (int) $req->get_param('exp');
        $sig   = strtolower((string) $req->get_param('sig'));

        if ($pid <= 0 || $uid <= 0 || $exp < time()) {
            return null;
        }
        if (!preg_match('/^(main|manifest|[a-f0-9]{40})$/', $asset) || !preg_match('/^[a-f0-9]{64}$/', $sig)) {
            return null;
        }
        if (!hash_equals(self::sign($route, $pid, $uid, $asset, $exp), $sig)) {
            return null;
        }
        if (get_post_type($pid) !== PHS_CPT) {
            return null;
        }
        if (get_post_status($pid) !== 'publish' && !current_user_can('read_post', $pid)) {
            return null;
        }
        $unlock = PHS_Database::get_valid_unlock_by_id($pid, $uid);
        if (!$unlock) {
            return null;
        }
        return ['project_id' => $pid, 'unlock' => $unlock, 'asset' => $asset];
    }

    private static function deny(int $status, string $msg): WP_REST_Response {
        $resp = new WP_REST_Response(['ok' => false, 'error' => $msg], $status);
        $resp->header('Cache-Control', 'no-store, private');
        return $resp;
    }

    /* -------------------------------------------------------------------------
     * GET /download
     * ---------------------------------------------------------------------- */

    public static function handle_download(WP_REST_Request $req) {
        if (class_exists('PHS_Rest_Api') && !PHS_Rest_Api::check_rate_limit('dl_file', 60, 10 * MINUTE_IN_SECONDS)) {
            return self::deny(429, 'Too many download requests. Please wait a few minutes.');
        }
        $v = self::verify_request($req, 'download');
        if (!$v || $v['asset'] === 'manifest') {
            return self::deny(403, 'This download link is invalid or has expired. Reload the project page to get a fresh link.');
        }
        $pid = (int) $v['project_id'];

        if ($v['asset'] === 'main') {
            $target = (string) get_post_meta($pid, '_phs_pay_download_url', true);
        } else {
            $map    = get_transient('phs_mf_assets_' . $pid);
            $target = is_array($map) ? (string) ($map[$v['asset']] ?? '') : '';
        }
        $target = esc_url_raw($target, ['http', 'https']);
        if ($target === '') {
            return self::deny(404, 'File not found. Reload the project page to get a fresh link.');
        }

        $local = self::local_path_for_url($target);
        if ($local !== '') {
            self::stream_file($local, $pid, $v['unlock']); // exits
        }

        /**
         * Filter the redirect target for remote downloads, e.g. to return a presigned S3/R2/B2 URL.
         *
         * @param string $target    Absolute file URL.
         * @param int    $pid       Project ID.
         * @param array  $unlock    Unlock row.
         * @param string $asset     'main' or manifest asset hash.
         */
        $redirect = esc_url_raw((string) apply_filters('phs_download_redirect_url', $target, $pid, $v['unlock'], $v['asset']), ['http', 'https']);
        if ($redirect === '') {
            return self::deny(404, 'File not found.');
        }

        $resp = new WP_REST_Response(null, 302);
        $resp->header('Location', $redirect);
        $resp->header('Cache-Control', 'no-store, private');
        $resp->header('Referrer-Policy', 'no-referrer');
        return $resp;
    }

    /**
     * Map a URL inside the uploads directory to a readable local file path (or '' if not local / unsafe).
     */
    private static function local_path_for_url(string $url): string {
        $up      = wp_upload_dir(null, false);
        $baseurl = set_url_scheme(trailingslashit((string) $up['baseurl']), 'https');
        $clean   = set_url_scheme((string) strtok($url, '?#'), 'https');
        if ($baseurl === '' || !str_starts_with($clean, $baseurl)) {
            return '';
        }

        $rel  = rawurldecode(substr($clean, strlen($baseurl)));
        $base = realpath((string) $up['basedir']);
        $path = realpath((string) $up['basedir'] . '/' . $rel);
        if ($base === false || $path === false || !is_file($path) || !is_readable($path)) {
            return '';
        }
        if (!str_starts_with(wp_normalize_path($path), trailingslashit(wp_normalize_path($base)))) {
            return '';
        }
        // Never stream dotfiles or server-side code / config files
        $basename = wp_basename($path);
        if (str_starts_with($basename, '.') || preg_match('/\.(php\d?|phtml|phar|ini|htpasswd)$/i', $basename)) {
            return '';
        }
        return $path;
    }

    private static function stream_file(string $path, int $pid, array $unlock): void {
        $name = sanitize_file_name(wp_basename($path));

        nocache_headers();
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');

        /**
         * Offload the transfer to the web server (X-Sendfile / X-Accel-Redirect).
         * Send the offload header yourself and return true to stop PHP streaming.
         */
        if (apply_filters('phs_download_offload', false, $path, $pid, $unlock)) {
            exit;
        }

        $size = filesize($path);
        if ($size !== false) {
            header('Content-Length: ' . $size);
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        readfile($path);
        exit;
    }

    /* -------------------------------------------------------------------------
     * GET /manifest (gated manifest proxy with signed asset links)
     * ---------------------------------------------------------------------- */

    public static function handle_manifest(WP_REST_Request $req) {
        if (class_exists('PHS_Rest_Api') && !PHS_Rest_Api::check_rate_limit('dl_mf', 60, 10 * MINUTE_IN_SECONDS)) {
            return self::deny(429, 'Too many manifest requests. Please wait a few minutes.');
        }
        $v = self::verify_request($req, 'manifest');
        if (!$v || $v['asset'] !== 'manifest') {
            return self::deny(403, 'This manifest link is invalid or has expired. Reload the project page.');
        }
        $pid = (int) $v['project_id'];
        $src = (string) get_post_meta($pid, '_phs_manifest_url', true);
        if ($src === '' || (!self::local_path_for_url($src) && !wp_http_validate_url($src))) {
            return self::deny(404, 'No release manifest configured.');
        }

        $data = self::fetch_manifest($src);
        if (is_wp_error($data)) {
            $detail = current_user_can('manage_options') ? (' ' . $data->get_error_message()) : '';
            return self::deny(502, 'Could not load the release manifest.' . $detail);
        }

        $map = get_transient('phs_mf_assets_' . $pid);
        if (!is_array($map)) {
            $map = [];
        }
        $data = self::rewrite_assets($data, $src, $pid, $v['unlock'], $map);
        if (count($map) > self::MAX_ASSETS) {
            $map = array_slice($map, -self::MAX_ASSETS, null, true);
        }
        set_transient('phs_mf_assets_' . $pid, $map, self::ASSET_TTL);

        $resp = new WP_REST_Response($data, 200);
        $resp->header('Cache-Control', 'no-store, private');
        return $resp;
    }

    private static function fetch_manifest(string $url) {
        $key    = 'phs_mf_' . md5($url);
        $cached = get_transient($key);
        if (is_array($cached)) {
            return $cached;
        }

        $body  = null;
        $local = self::local_path_for_url($url);
        if ($local !== '' && preg_match('/\.json$/i', $local)) {
            $size = filesize($local);
            if ($size !== false && $size <= self::MAX_MANIFEST) {
                $raw = @file_get_contents($local);
                if (is_string($raw)) {
                    $body = $raw;
                }
            }
        }

        if ($body === null) {
            // wp_safe_remote_get blocks internal/private hosts (SSRF protection for author-supplied URLs)
            $resp = wp_safe_remote_get($url, [
                'timeout'             => 15,
                'redirection'         => 5,
                'limit_response_size' => self::MAX_MANIFEST,
                'user-agent'          => 'Mozilla/5.0 (compatible; ProjectHubSuite/' . PHS_VERSION . ')',
                'headers'             => ['Accept' => 'application/json, */*;q=0.8'],
            ]);
            if (is_wp_error($resp)) {
                $msg = $resp->get_error_message();
                error_log('[PHS] Manifest fetch failed: ' . $msg);
                return new WP_Error('phs_mf_net', 'Upstream fetch failed: ' . $msg);
            }
            $code = (int) wp_remote_retrieve_response_code($resp);
            if ($code !== 200) {
                error_log('[PHS] Manifest fetch HTTP ' . $code . ' for ' . $url);
                return new WP_Error('phs_mf_http', 'Upstream manifest returned HTTP ' . $code . '.');
            }
            $body = (string) wp_remote_retrieve_body($resp);
        }

        // Strip UTF-8 BOM if present (common on Windows-generated JSON files)
        $body = preg_replace('/^\xEF\xBB\xBF/', '', $body) ?? $body;
        $data = json_decode($body, true);
        if (!is_array($data)) {
            $jerr = function_exists('json_last_error_msg') ? json_last_error_msg() : 'invalid JSON';
            error_log('[PHS] Manifest JSON parse error: ' . $jerr);
            return new WP_Error('phs_mf_json', 'Upstream manifest is not valid JSON (' . $jerr . ').');
        }
        set_transient($key, $data, self::MANIFEST_TTL);
        return $data;
    }

    private static function rewrite_assets(array $node, string $manifest_url, int $pid, array $unlock, array &$map): array {
        foreach ($node as $k => $val) {
            if (is_array($val)) {
                $node[$k] = self::rewrite_assets($val, $manifest_url, $pid, $unlock, $map);
                continue;
            }
            if (!is_string($k) || !is_string($val) || !in_array($k, self::URL_KEYS, true)) {
                continue;
            }
            $abs = self::resolve_asset($manifest_url, $val);
            if ($abs === '') {
                $node[$k] = '';
                continue;
            }
            $hash       = sha1($abs);
            $map[$hash] = $abs;
            $node[$k]   = self::signed_url('download', $pid, $unlock, $hash);
        }
        return $node;
    }

    /**
     * Server-side mirror of the portal JS resolveAsset(): resolve a manifest-relative asset path to an absolute http(s) URL.
     */
    private static function resolve_asset(string $manifest_url, string $rel): string {
        $rel = trim($rel);
        if ($rel === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $rel)) {
            return esc_url_raw($rel, ['http', 'https']);
        }
        if (str_starts_with($rel, '//') || preg_match('#^[a-z][a-z0-9+.\-]*:#i', $rel)) {
            return '';
        }

        $clean = (string) strtok($manifest_url, '?#');
        $dir   = substr($clean, 0, (int) strrpos($clean, '/') + 1);

        if (str_starts_with($rel, '/')) {
            $p = wp_parse_url($clean);
            if (empty($p['scheme']) || empty($p['host'])) {
                return '';
            }
            $origin = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
            return esc_url_raw($origin . $rel, ['http', 'https']);
        }
        if (str_ends_with(strtolower($dir), '/patches/') && preg_match('#^(patches|releases)/#i', $rel)) {
            return esc_url_raw(substr($dir, 0, -strlen('patches/')) . $rel, ['http', 'https']);
        }
        return esc_url_raw($dir . preg_replace('#^\./#', '', $rel), ['http', 'https']);
    }
}
