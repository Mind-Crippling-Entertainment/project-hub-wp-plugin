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

    public static function install(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();
        $t_don   = self::donations_table();
        $t_trk   = self::tracker_table();
        $t_vot   = self::votes_table();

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
        ";

        dbDelta($sql);
        update_option('phs_db_version', PHS_VERSION);
    }

    public static function maybe_upgrade(): void {
        if (get_option('phs_db_version') !== PHS_VERSION) {
            self::install();
        }
    }

    public static function voter_hash(): string {
        if (is_user_logged_in()) {
            return hash('sha256', 'u_' . get_current_user_id() . '|phs_v1|' . wp_salt('auth'));
        }
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        return hash('sha256', $ip . '|phs_v1|' . wp_salt('auth'));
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

        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$t_vot} WHERE item_id = %d AND voter_hash = %s",
            $item_id,
            $hash
        ));
        if ($exists) {
            return ['voted' => false, 'reason' => 'already_voted'];
        }

        $wpdb->insert($t_vot, [
            'item_id'    => $item_id,
            'voter_hash' => $hash,
            'created_at' => current_time('mysql', true),
        ]);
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

        $out = [];
        foreach ($projects as $p) {
            $pid  = $p->ID;
            $d    = $don_rows[$pid] ?? null;
            $t    = $trk_rows[$pid] ?? null;
            $goal = max(0.0, (float) get_post_meta($pid, '_phs_donation_goal', true));
            $raised = $d ? round((float) $d->total, 2) : 0.0;

            $out[] = [
                'id'             => $pid,
                'title'          => get_the_title($pid),
                'status'         => $p->post_status,
                'permalink'      => get_permalink($pid),
                'goal'           => $goal,
                'raised'         => $raised,
                'percent'        => $goal > 0 ? min(100, round(($raised / $goal) * 100, 1)) : 0,
                'donation_count' => $d ? (int) $d->cnt : 0,
                'general_total'  => $d ? round((float) $d->gen_total, 2) : 0.0,
                'bug_total'      => $d ? round((float) $d->bug_total, 2) : 0.0,
                'feature_total'  => $d ? round((float) $d->feat_total, 2) : 0.0,
                'open_bugs'      => $t ? (int) $t->open_bugs : 0,
                'open_features'  => $t ? (int) $t->open_features : 0,
                'total_items'    => $t ? (int) $t->total_items : 0,
                'manifest_url'   => (string) get_post_meta($pid, '_phs_manifest_url', true),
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
}
