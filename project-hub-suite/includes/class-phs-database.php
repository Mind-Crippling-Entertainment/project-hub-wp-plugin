<?php
/**
 * Custom WordPress Database Tables & Query Helpers for Per-Project Donations, Bugs, and Feature Requests.
 *
 * Tables:
 *   {prefix}phs_donations     — Verified PayPal donations per project (general | bug_fix | feature)
 *   {prefix}phs_tracker_items — Bug/Issue reports & Feature requests per project
 *   {prefix}phs_tracker_votes — Per-visitor upvote deduplication
 *
 * @package PHS
 */

if (!defined('ABSPATH')) {
    exit;
}

class PHS_Database {

    public static function donations_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'phs_donations';
    }

    public static function tracker_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'phs_tracker_items';
    }

    public static function votes_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'phs_tracker_votes';
    }

    public static function discounts_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'phs_discount_codes';
    }

    public static function unlocks_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'phs_download_unlocks';
    }

    public static function install(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();
        $t_don   = self::donations_table();
        $t_trk   = self::tracker_table();
        $t_vot   = self::votes_table();
        $t_disc  = self::discounts_table();
        $t_unl   = self::unlocks_table();

        $sql = "
            CREATE TABLE {$t_don} (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                project_id BIGINT UNSIGNED NOT NULL,
                paypal_order_id VARCHAR(64) NOT NULL,
                paypal_capture_id VARCHAR(64) NOT NULL,
                donation_type VARCHAR(24) NOT NULL DEFAULT 'general',
                tracker_item_id BIGINT UNSIGNED DEFAULT NULL,
                display_name VARCHAR(64) NOT NULL DEFAULT 'Anonymous',
                is_anonymous TINYINT(1) NOT NULL DEFAULT 0,
                payer_email VARCHAR(120) NOT NULL DEFAULT '',
                amount DECIMAL(10,2) NOT NULL,
                currency VARCHAR(8) NOT NULL DEFAULT 'USD',
                message VARCHAR(255) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_order (paypal_order_id),
                KEY idx_project (project_id),
                KEY idx_item (tracker_item_id)
            ) {$charset};

            CREATE TABLE {$t_trk} (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                project_id BIGINT UNSIGNED NOT NULL,
                item_type VARCHAR(16) NOT NULL DEFAULT 'feature',
                title VARCHAR(140) NOT NULL,
                category VARCHAR(48) NOT NULL DEFAULT 'General',
                priority VARCHAR(16) NOT NULL DEFAULT 'Normal',
                description TEXT NOT NULL,
                author_name VARCHAR(64) NOT NULL DEFAULT 'Anonymous',
                is_anonymous TINYINT(1) NOT NULL DEFAULT 0,
                status VARCHAR(24) NOT NULL DEFAULT 'Open',
                votes INT UNSIGNED NOT NULL DEFAULT 1,
                backed_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_proj_type (project_id, item_type)
            ) {$charset};

            CREATE TABLE {$t_vot} (
                item_id BIGINT UNSIGNED NOT NULL,
                voter_hash CHAR(64) NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (item_id, voter_hash)
            ) {$charset};

            CREATE TABLE {$t_disc} (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                code VARCHAR(64) NOT NULL,
                project_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                discount_type VARCHAR(16) NOT NULL DEFAULT 'percent',
                discount_value DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                max_uses INT UNSIGNED NOT NULL DEFAULT 0,
                used_count INT UNSIGNED NOT NULL DEFAULT 0,
                expires_at DATETIME DEFAULT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                notes VARCHAR(255) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_code (code),
                KEY idx_project_active (project_id, is_active)
            ) {$charset};

            CREATE TABLE {$t_unl} (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                project_id BIGINT UNSIGNED NOT NULL,
                unlock_token CHAR(64) NOT NULL,
                paypal_order_id VARCHAR(64) NOT NULL DEFAULT '',
                paypal_capture_id VARCHAR(64) NOT NULL DEFAULT '',
                pricing_mode VARCHAR(16) NOT NULL DEFAULT 'fixed',
                base_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                sale_applied TINYINT(1) NOT NULL DEFAULT 0,
                discount_code_id BIGINT UNSIGNED DEFAULT NULL,
                discount_code VARCHAR(64) NOT NULL DEFAULT '',
                discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                final_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                currency VARCHAR(8) NOT NULL DEFAULT 'USD',
                buyer_email VARCHAR(120) NOT NULL DEFAULT '',
                buyer_name VARCHAR(64) NOT NULL DEFAULT '',
                expires_at DATETIME DEFAULT NULL,
                revoked_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_token (unlock_token),
                KEY idx_project (project_id),
                KEY idx_order (paypal_order_id),
                KEY idx_capture (paypal_capture_id)
            ) {$charset};
        ";

        dbDelta($sql);
        if (class_exists('PHS_Downloads')) {
            PHS_Downloads::ensure_protected_dir();
        }
        update_option('phs_db_version', PHS_VERSION);
    }

    public static function maybe_upgrade(): void {
        if (get_option('phs_db_version') !== PHS_VERSION) {
            self::install();
        }
    }

    public static function client_ip_bucket(): string {
        $ip     = trim((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
        $packed = @inet_pton($ip);
        if ($packed !== false && strlen($packed) === 16) {
            // Bucket IPv6 addresses by /64 prefix to prevent trivial rate-limit and vote-stuffing bypasses
            $masked = @inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8));
            if (is_string($masked) && $masked !== '') {
                return $masked . '/64';
            }
        }
        return $ip !== '' ? $ip : '0.0.0.0';
    }

    public static function voter_hash(): string {
        if (is_user_logged_in()) {
            return hash('sha256', 'u_' . get_current_user_id() . '|phs_v1|' . wp_salt('auth'));
        }
        return hash('sha256', self::client_ip_bucket() . '|phs_v1|' . wp_salt('auth'));
    }

    public static function record_donation(array $row): bool {
        global $wpdb;
        $t_don = self::donations_table();
        $t_trk = self::tracker_table();
        $now   = current_time('mysql', true);

        $item_id = !empty($row['tracker_item_id']) && (int) $row['tracker_item_id'] > 0
            ? (int) $row['tracker_item_id']
            : null;

        if ($item_id !== null) {
            $inserted = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$t_don}
                    (project_id, paypal_order_id, paypal_capture_id, donation_type, tracker_item_id, display_name, is_anonymous, payer_email, amount, currency, message, created_at)
                 VALUES (%d, %s, %s, %s, %d, %s, %d, %s, %f, %s, %s, %s)",
                (int) $row['project_id'],
                (string) $row['paypal_order_id'],
                (string) $row['paypal_capture_id'],
                (string) $row['donation_type'],
                $item_id,
                (string) $row['display_name'],
                !empty($row['is_anonymous']) ? 1 : 0,
                (string) ($row['payer_email'] ?? ''),
                round((float) $row['amount'], 2),
                (string) $row['currency'],
                (string) ($row['message'] ?? ''),
                $now
            ));
        } else {
            $inserted = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$t_don}
                    (project_id, paypal_order_id, paypal_capture_id, donation_type, tracker_item_id, display_name, is_anonymous, payer_email, amount, currency, message, created_at)
                 VALUES (%d, %s, %s, %s, NULL, %s, %d, %s, %f, %s, %s, %s)",
                (int) $row['project_id'],
                (string) $row['paypal_order_id'],
                (string) $row['paypal_capture_id'],
                (string) $row['donation_type'],
                (string) $row['display_name'],
                !empty($row['is_anonymous']) ? 1 : 0,
                (string) ($row['payer_email'] ?? ''),
                round((float) $row['amount'], 2),
                (string) $row['currency'],
                (string) ($row['message'] ?? ''),
                $now
            ));
        }

        if ($inserted && $item_id !== null) {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$t_trk} SET backed_amount = backed_amount + %f, updated_at = %s WHERE id = %d AND project_id = %d",
                round((float) $row['amount'], 2),
                $now,
                $item_id,
                (int) $row['project_id']
            ));
        }

        return (bool) $inserted;
    }

    public static function tracker_item_belongs_to_project(int $item_id, int $project_id): bool {
        global $wpdb;
        if ($item_id <= 0 || $project_id <= 0) {
            return false;
        }
        $t_trk = self::tracker_table();
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$t_trk} WHERE id = %d AND project_id = %d",
            $item_id,
            $project_id
        ));
    }

    public static function add_tracker_item(array $data): int {
        global $wpdb;
        $t_trk = self::tracker_table();
        $t_vot = self::votes_table();
        $now   = current_time('mysql', true);

        $wpdb->insert($t_trk, [
            'project_id'    => (int) $data['project_id'],
            'item_type'     => $data['item_type'] === 'bug' ? 'bug' : 'feature',
            'title'         => (string) $data['title'],
            'category'      => (string) ($data['category'] ?: 'General'),
            'priority'      => (string) ($data['priority'] ?: 'Normal'),
            'description'   => (string) $data['description'],
            'author_name'   => (string) ($data['author_name'] ?: 'Anonymous'),
            'is_anonymous'  => !empty($data['is_anonymous']) ? 1 : 0,
            'status'        => 'Open',
            'votes'         => 1,
            'backed_amount' => 0.00,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);

        $id = (int) $wpdb->insert_id;
        if ($id > 0) {
            $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$t_vot} (item_id, voter_hash, created_at) VALUES (%d, %s, %s)",
                $id,
                self::voter_hash(),
                $now
            ));
        }
        return $id;
    }

    public static function vote_tracker_item(int $item_id, int $project_id = 0): array {
        global $wpdb;
        $t_trk = self::tracker_table();
        $t_vot = self::votes_table();
        $hash  = self::voter_hash();

        if ($project_id > 0 && !self::tracker_item_belongs_to_project($item_id, $project_id)) {
            return ['voted' => false, 'reason' => 'not_found'];
        }

        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$t_vot} (item_id, voter_hash, created_at) VALUES (%d, %s, %s)",
            $item_id,
            $hash,
            current_time('mysql', true)
        ));
        if ((int) $inserted !== 1) {
            return ['voted' => false, 'reason' => 'already_voted'];
        }

        $wpdb->query($wpdb->prepare(
            "UPDATE {$t_trk} SET votes = votes + 1 WHERE id = %d",
            $item_id
        ));

        return ['voted' => true];
    }

    public static function update_tracker_status(int $item_id, string $status): void {
        global $wpdb;
        $allowed = ['Open', 'In Progress', 'Planned', 'Fixed', 'Completed', 'Closed'];
        if (!in_array($status, $allowed, true)) {
            return;
        }
        $wpdb->update(
            self::tracker_table(),
            ['status' => $status, 'updated_at' => current_time('mysql', true)],
            ['id' => $item_id]
        );
    }

    public static function delete_tracker_item(int $item_id): void {
        global $wpdb;
        $wpdb->delete(self::votes_table(), ['item_id' => $item_id]);
        $wpdb->delete(self::tracker_table(), ['id' => $item_id]);
    }

    public static function get_project_summary(int $project_id): array {
        global $wpdb;
        $t_don = self::donations_table();
        $t_trk = self::tracker_table();

        $donations = $wpdb->get_results($wpdb->prepare(
            "SELECT id, donation_type, tracker_item_id, display_name, is_anonymous, amount, currency, message, created_at
             FROM {$t_don} WHERE project_id = %d ORDER BY id DESC",
            $project_id
        ), ARRAY_A) ?: [];

        $items = $wpdb->get_results($wpdb->prepare(
            "SELECT id, item_type, title, category, priority, description, author_name, status, votes, backed_amount, created_at
             FROM {$t_trk} WHERE project_id = %d ORDER BY backed_amount DESC, votes DESC, id DESC",
            $project_id
        ), ARRAY_A) ?: [];

        $goal        = max(0.0, (float) get_post_meta($project_id, '_phs_donation_goal', true));
        $total_raised = 0.0;
        $contrib_map = [];
        $recent      = [];

        foreach ($donations as $d) {
            $amt     = round((float) $d['amount'], 2);
            $total_raised += $amt;
            $is_anon = ((int) $d['is_anonymous']) === 1;
            $label   = $is_anon ? 'Anonymous Supporters' : (string) $d['display_name'];
            $key     = strtolower($label);
            if (!isset($contrib_map[$key])) {
                $contrib_map[$key] = [
                    'name'           => $label,
                    'is_anonymous'   => $is_anon,
                    'total_amount'   => 0.0,
                    'donation_count' => 0,
                ];
            }
            $contrib_map[$key]['total_amount'] = round($contrib_map[$key]['total_amount'] + $amt, 2);
            $contrib_map[$key]['donation_count']++;

            if (count($recent) < 25) {
                $recent[] = [
                    'id'              => (int) $d['id'],
                    'donation_type'   => (string) $d['donation_type'],
                    'tracker_item_id' => (int) ($d['tracker_item_id'] ?? 0),
                    'display_name'    => $is_anon ? 'Anonymous' : (string) $d['display_name'],
                    'is_anonymous'    => $is_anon,
                    'amount'          => $amt,
                    'currency'        => (string) $d['currency'],
                    'message'         => (string) $d['message'],
                    'created_at'      => gmdate('c', strtotime((string) $d['created_at']) ?: time()),
                ];
            }
        }

        $contributors = array_values($contrib_map);
        usort($contributors, static fn($a, $b) => $b['total_amount'] <=> $a['total_amount']);

        $bug_count  = 0;
        $feat_count = 0;
        foreach ($items as $it) {
            if (($it['item_type'] ?? '') === 'bug') {
                $bug_count++;
            } else {
                $feat_count++;
            }
        }

        return [
            'ok'               => true,
            'project_id'       => $project_id,
            'goal_amount'      => round($goal, 2),
            'goal_percent'     => $goal > 0 ? min(100, round(($total_raised / $goal) * 100, 1)) : 0,
            'total_raised'     => round($total_raised, 2),
            'donation_count'   => count($donations),
            'bug_count'        => $bug_count,
            'feature_count'    => $feat_count,
            'contributors'     => $contributors,
            'recent_donations' => $recent,
            'tracker_items'    => $items,
        ];
    }

    /**
     * Admin aggregate metrics across ALL projects for the Status Dashboard.
     */
    public static function get_all_projects_admin_stats(): array {
        global $wpdb;
        $t_don = self::donations_table();
        $t_trk = self::tracker_table();
        $t_unl = self::unlocks_table();

        $projects = get_posts([
            'post_type'      => PHS_CPT,
            'post_status'    => ['publish', 'draft', 'private'],
            'posts_per_page' => 200,
            'orderby'        => 'title',
            'order'          => 'ASC',
        ]);

        $don_rows = $wpdb->get_results(
            "SELECT project_id, COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total,
                    SUM(CASE WHEN donation_type = 'bug_fix' THEN amount ELSE 0 END) AS bug_total,
                    SUM(CASE WHEN donation_type = 'feature' THEN amount ELSE 0 END) AS feat_total,
                    SUM(CASE WHEN donation_type = 'general' THEN amount ELSE 0 END) AS gen_total
             FROM {$t_don} GROUP BY project_id",
            OBJECT_K
        ) ?: [];

        $trk_rows = $wpdb->get_results(
            "SELECT project_id,
                    SUM(CASE WHEN item_type = 'bug' AND status NOT IN ('Fixed','Closed') THEN 1 ELSE 0 END) AS open_bugs,
                    SUM(CASE WHEN item_type = 'feature' AND status NOT IN ('Completed','Closed') THEN 1 ELSE 0 END) AS open_features,
                    COUNT(*) AS total_items
             FROM {$t_trk} GROUP BY project_id",
            OBJECT_K
        ) ?: [];

        $unl_rows = $wpdb->get_results(
            "SELECT project_id, COUNT(*) AS cnt, COALESCE(SUM(final_amount), 0) AS total
             FROM {$t_unl} GROUP BY project_id",
            OBJECT_K
        ) ?: [];

        $out = [];
        foreach ($projects as $p) {
            $pid    = $p->ID;
            $d      = $don_rows[$pid] ?? null;
            $t      = $trk_rows[$pid] ?? null;
            $u      = $unl_rows[$pid] ?? null;
            $goal   = max(0.0, (float) get_post_meta($pid, '_phs_donation_goal', true));
            $raised = $d ? round((float) $d->total, 2) : 0.0;

            $out[] = [
                'id'                   => $pid,
                'title'                => get_the_title($pid),
                'status'               => $p->post_status,
                'permalink'            => get_permalink($pid),
                'goal'                 => $goal,
                'raised'               => $raised,
                'percent'              => $goal > 0 ? min(100, round(($raised / $goal) * 100, 1)) : 0,
                'donation_count'       => $d ? (int) $d->cnt : 0,
                'general_total'        => $d ? round((float) $d->gen_total, 2) : 0.0,
                'bug_total'            => $d ? round((float) $d->bug_total, 2) : 0.0,
                'feature_total'        => $d ? round((float) $d->feat_total, 2) : 0.0,
                'open_bugs'            => $t ? (int) $t->open_bugs : 0,
                'open_features'        => $t ? (int) $t->open_features : 0,
                'total_items'          => $t ? (int) $t->total_items : 0,
                'manifest_url'         => (string) get_post_meta($pid, '_phs_manifest_url', true),
                'pay_enabled'          => ((int) get_post_meta($pid, '_phs_pay_enabled', true)) === 1,
                'download_sales_count' => $u ? (int) $u->cnt : 0,
                'download_sales_total' => $u ? round((float) $u->total, 2) : 0.0,
            ];
        }

        return $out;
    }

    public static function get_project_donations_admin(int $project_id): array {
        global $wpdb;
        $t_don = self::donations_table();
        $t_trk = self::tracker_table();
        return $wpdb->get_results($wpdb->prepare(
            "SELECT d.*, t.title AS tracker_title, t.item_type AS tracker_type
             FROM {$t_don} d
             LEFT JOIN {$t_trk} t ON t.id = d.tracker_item_id
             WHERE d.project_id = %d
             ORDER BY d.id DESC",
            $project_id
        ), ARRAY_A) ?: [];
    }

    public static function get_project_tracker_admin(int $project_id): array {
        global $wpdb;
        $t_trk = self::tracker_table();
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$t_trk} WHERE project_id = %d ORDER BY backed_amount DESC, votes DESC, id DESC",
            $project_id
        ), ARRAY_A) ?: [];
    }

    /* -------------------------------------------------------------------------
     * Discount Codes CRUD & Atomic Redemption
     * ---------------------------------------------------------------------- */

    public static function normalize_code(string $code): string {
        $clean = strtoupper(trim(preg_replace('/[^A-Za-z0-9_\-]/', '', $code) ?? ''));
        return substr($clean, 0, 64);
    }

    public static function get_discount_codes(int $project_id = -1): array {
        global $wpdb;
        $t_disc = self::discounts_table();
        if ($project_id >= 0) {
            return $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$t_disc} WHERE project_id = %d ORDER BY id DESC",
                $project_id
            ), ARRAY_A) ?: [];
        }
        return $wpdb->get_results(
            "SELECT * FROM {$t_disc} ORDER BY id DESC",
            ARRAY_A
        ) ?: [];
    }

    public static function get_discount_code_by_id(int $id): ?array {
        global $wpdb;
        if ($id <= 0) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM " . self::discounts_table() . " WHERE id = %d",
            $id
        ), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    public static function get_discount_code_by_code(string $code): ?array {
        global $wpdb;
        $norm = self::normalize_code($code);
        if ($norm === '') {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM " . self::discounts_table() . " WHERE code = %s",
            $norm
        ), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    public static function save_discount_code(array $data) {
        global $wpdb;
        $t_disc = self::discounts_table();
        $now    = current_time('mysql', true);

        $id   = (int) ($data['id'] ?? 0);
        $code = self::normalize_code((string) ($data['code'] ?? ''));
        if ($code === '' || strlen($code) < 8) {
            return new WP_Error('invalid_code', 'Discount code must be at least 8 alphanumeric characters.');
        }

        $type = (string) ($data['discount_type'] ?? 'percent');
        if (!in_array($type, ['percent', 'fixed', 'free'], true)) {
            $type = 'percent';
        }

        $val = round(max(0.0, (float) ($data['discount_value'] ?? 0)), 2);
        if ($type === 'free') {
            $val = 100.00;
        } elseif ($type === 'percent') {
            $val = min(100.00, $val);
        }

        $project_id = max(0, (int) ($data['project_id'] ?? 0));
        $max_uses   = max(0, (int) ($data['max_uses'] ?? 0));
        $is_active  = !empty($data['is_active']) ? 1 : 0;
        $notes      = substr(sanitize_text_field((string) ($data['notes'] ?? '')), 0, 255);

        $expires_raw = trim((string) ($data['expires_at'] ?? ''));
        $expires_at  = null;
        if ($expires_raw !== '') {
            $utc = new DateTimeZone('UTC');
            $dt  = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $expires_raw, $utc);
            if ($dt === false) {
                try {
                    $dt = new DateTimeImmutable($expires_raw, $utc);
                } catch (Exception $e) {
                    $dt = false;
                }
            }
            if ($dt instanceof DateTimeImmutable) {
                $expires_at = $dt->setTimezone($utc)->format('Y-m-d H:i:s');
            }
        }

        // Check duplicate code
        $existing = self::get_discount_code_by_code($code);
        if ($existing && (int) $existing['id'] !== $id) {
            return new WP_Error('duplicate_code', 'That discount code already exists.');
        }

        $row = [
            'code'           => $code,
            'project_id'     => $project_id,
            'discount_type'  => $type,
            'discount_value' => $val,
            'max_uses'       => $max_uses,
            'expires_at'     => $expires_at,
            'is_active'      => $is_active,
            'notes'          => $notes,
            'updated_at'     => $now,
        ];

        if ($id > 0) {
            $wpdb->update($t_disc, $row, ['id' => $id]);
            return $id;
        }

        $row['used_count'] = 0;
        $row['created_at'] = $now;
        $ok = $wpdb->insert($t_disc, $row);
        if (!$ok) {
            return new WP_Error('db_error', 'Could not save discount code.');
        }
        return (int) $wpdb->insert_id;
    }

    public static function toggle_discount_code(int $id): void {
        global $wpdb;
        if ($id <= 0) {
            return;
        }
        $t_disc = self::discounts_table();
        $wpdb->query($wpdb->prepare(
            "UPDATE {$t_disc} SET is_active = IF(is_active = 1, 0, 1), updated_at = %s WHERE id = %d",
            current_time('mysql', true),
            $id
        ));
    }

    public static function delete_discount_code(int $id): void {
        global $wpdb;
        if ($id <= 0) {
            return;
        }
        $wpdb->delete(self::discounts_table(), ['id' => $id]);
    }

    /**
     * Atomically increment used_count if the code is active, unexpired, and under max_uses.
     */
    public static function redeem_discount_code(int $id): bool {
        global $wpdb;
        if ($id <= 0) {
            return false;
        }
        $t_disc = self::discounts_table();
        $now    = current_time('mysql', true);

        $affected = $wpdb->query($wpdb->prepare(
            "UPDATE {$t_disc}
             SET used_count = used_count + 1, updated_at = %s
             WHERE id = %d
               AND is_active = 1
               AND (max_uses = 0 OR used_count < max_uses)
               AND (expires_at IS NULL OR expires_at > %s)",
            $now,
            $id,
            $now
        ));

        return $affected > 0;
    }

    /**
     * Roll back a previously reserved discount code redemption (e.g. if PayPal capture fails).
     */
    public static function release_discount_code(int $id): void {
        global $wpdb;
        if ($id <= 0) {
            return;
        }
        $t_disc = self::discounts_table();
        $wpdb->query($wpdb->prepare(
            "UPDATE {$t_disc}
             SET used_count = GREATEST(0, used_count - 1), updated_at = %s
             WHERE id = %d",
            current_time('mysql', true),
            $id
        ));
    }

    /* -------------------------------------------------------------------------
     * Paid Download Unlocks
     * ---------------------------------------------------------------------- */

    public static function get_unlock_by_order_id(string $order_id): ?array {
        global $wpdb;
        if ($order_id === '') {
            return null;
        }
        $t_unl = self::unlocks_table();
        $row   = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$t_unl} WHERE paypal_order_id = %s LIMIT 1",
            $order_id
        ), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    public static function record_download_unlock(array $row): string {
        global $wpdb;
        $t_unl = self::unlocks_table();
        $now   = current_time('mysql', true);
        $token = bin2hex(random_bytes(32));

        $project_id = (int) $row['project_id'];
        $expires_at = PHS_Paywall::compute_unlock_expires_at($project_id);

        $discount_id = !empty($row['discount_code_id']) && (int) $row['discount_code_id'] > 0
            ? (int) $row['discount_code_id']
            : null;

        $ok = $wpdb->insert($t_unl, [
            'project_id'        => $project_id,
            'unlock_token'      => $token,
            'paypal_order_id'   => (string) ($row['paypal_order_id'] ?? ''),
            'paypal_capture_id' => (string) ($row['paypal_capture_id'] ?? ''),
            'pricing_mode'      => (string) ($row['pricing_mode'] ?? 'fixed'),
            'base_price'        => round((float) ($row['base_price'] ?? 0), 2),
            'sale_applied'      => !empty($row['sale_applied']) ? 1 : 0,
            'discount_code_id'  => $discount_id,
            'discount_code'     => (string) ($row['discount_code'] ?? ''),
            'discount_amount'   => round((float) ($row['discount_amount'] ?? 0), 2),
            'final_amount'      => round((float) ($row['final_amount'] ?? 0), 2),
            'currency'          => (string) ($row['currency'] ?? 'USD'),
            'buyer_email'       => sanitize_email((string) ($row['buyer_email'] ?? '')),
            'buyer_name'        => substr(sanitize_text_field((string) ($row['buyer_name'] ?? '')), 0, 64),
            'expires_at'        => $expires_at,
            'created_at'        => $now,
        ]);

        return $ok ? $token : '';
    }

    public static function get_valid_unlock(int $project_id, string $token): ?array {
        global $wpdb;
        if ($project_id <= 0 || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $t_unl = self::unlocks_table();
        $now   = current_time('mysql', true);

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$t_unl}
             WHERE project_id = %d
               AND unlock_token = %s
               AND revoked_at IS NULL
               AND (expires_at IS NULL OR expires_at > %s)",
            $project_id,
            $token,
            $now
        ), ARRAY_A);

        return is_array($row) ? $row : null;
    }

    public static function get_valid_unlock_by_id(int $project_id, int $unlock_id): ?array {
        global $wpdb;
        if ($project_id <= 0 || $unlock_id <= 0) {
            return null;
        }
        $t_unl = self::unlocks_table();
        $now   = current_time('mysql', true);

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$t_unl}
             WHERE id = %d
               AND project_id = %d
               AND revoked_at IS NULL
               AND (expires_at IS NULL OR expires_at > %s)",
            $unlock_id,
            $project_id,
            $now
        ), ARRAY_A);

        return is_array($row) ? $row : null;
    }

    public static function revoke_unlock_by_capture_id(string $capture_id): int {
        global $wpdb;
        $capture_id = trim($capture_id);
        if ($capture_id === '') {
            return 0;
        }
        $t_unl = self::unlocks_table();
        $now   = current_time('mysql', true);
        return (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$t_unl}
             SET revoked_at = %s
             WHERE paypal_capture_id = %s
               AND revoked_at IS NULL",
            $now,
            $capture_id
        ));
    }

    public static function get_project_unlocks_admin(int $project_id): array {
        global $wpdb;
        $t_unl = self::unlocks_table();
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$t_unl} WHERE project_id = %d ORDER BY id DESC",
            $project_id
        ), ARRAY_A) ?: [];
    }
}
