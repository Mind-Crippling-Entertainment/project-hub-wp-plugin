<?php
/**
 * WordPress Admin Dashboard for Project Hub Suite:
 *   - Donations & Goals Status Overview (all projects with progress bars)
 *   - Click-through Project Fine-Detail View (Transactions + CSV Export + Issue/Feature Status Manager)
 *   - PayPal Orders v2 Settings
 *
 * @package PHS
 */

if (!defined('ABSPATH')) {
    exit;
}

class PHS_Admin {

    public static function init(): void {
        add_action('admin_menu', [__CLASS__, 'register_menus']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_admin_css']);
        add_action('admin_post_phs_save_paypal', [__CLASS__, 'handle_save_paypal']);
        add_action('admin_post_phs_update_item_status', [__CLASS__, 'handle_update_item_status']);
        add_action('admin_post_phs_delete_item', [__CLASS__, 'handle_delete_item']);
        add_action('admin_post_phs_export_csv', [__CLASS__, 'handle_export_csv']);
        add_action('admin_post_phs_save_discount', [__CLASS__, 'handle_save_discount']);
        add_action('admin_post_phs_toggle_discount', [__CLASS__, 'handle_toggle_discount']);
        add_action('admin_post_phs_delete_discount', [__CLASS__, 'handle_delete_discount']);
    }

    public static function register_menus(): void {
        $parent = 'edit.php?post_type=' . PHS_CPT;

        add_submenu_page(
            $parent,
            __('Donations & Goals Status', 'project-hub-suite'),
            __('Donations & Goals', 'project-hub-suite'),
            'manage_options',
            'phs-status',
            [__CLASS__, 'render_status_page']
        );

        add_submenu_page(
            $parent,
            __('Discount Codes', 'project-hub-suite'),
            __('Discount Codes', 'project-hub-suite'),
            'manage_options',
            'phs-discounts',
            [__CLASS__, 'render_discounts_page']
        );

        add_submenu_page(
            $parent,
            __('PayPal & Pay Button Settings', 'project-hub-suite'),
            __('PayPal & Pay Button', 'project-hub-suite'),
            'manage_options',
            'phs-paypal-settings',
            [__CLASS__, 'render_paypal_settings_page']
        );
    }

    public static function enqueue_admin_css(string $hook): void {
        if (str_contains($hook, 'phs-status') || str_contains($hook, 'phs-paypal-settings') || str_contains($hook, 'phs-discounts')) {
            wp_enqueue_style('phs-admin', PHS_PLUGIN_URL . 'assets/css/phs-admin.css', [], PHS_VERSION);
        }
    }

    public static function handle_save_paypal(): void {
        check_admin_referer('phs_save_paypal');
        if (!current_user_can('manage_options')) {
            wp_die('Permission denied.');
        }
        $raw_saved  = get_option(PHS_OPTION_SETTINGS, []);
        if (!is_array($raw_saved)) {
            $raw_saved = [];
        }
        $const_sec  = defined('PHS_PAYPAL_CLIENT_SECRET') && is_string(PHS_PAYPAL_CLIENT_SECRET) && PHS_PAYPAL_CLIENT_SECRET !== '';
        $newSecret  = sanitize_text_field(wp_unslash($_POST['client_secret'] ?? ''));

        $btn_color = sanitize_text_field(wp_unslash($_POST['pay_button_color'] ?? 'gold'));
        if (!in_array($btn_color, ['gold', 'blue', 'silver', 'white', 'black'], true)) {
            $btn_color = 'gold';
        }
        $btn_paypal_label = sanitize_text_field(wp_unslash($_POST['pay_button_paypal_label'] ?? 'pay'));
        if (!in_array($btn_paypal_label, ['pay', 'buynow', 'checkout', 'paypal'], true)) {
            $btn_paypal_label = 'pay';
        }

        $currency_clean = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string) wp_unslash($_POST['currency'] ?? 'USD')) ?: 'USD', 0, 3));
        if (strlen($currency_clean) !== 3) {
            $currency_clean = 'USD';
        }

        // Never persist the wp-config.php constant into wp_options
        $stored_secret = $const_sec
            ? ''
            : ($newSecret !== '' ? $newSecret : (string) ($raw_saved['client_secret'] ?? ''));

        $opts = [
            'environment'             => (($_POST['environment'] ?? 'sandbox') === 'live') ? 'live' : 'sandbox',
            'client_id'               => sanitize_text_field(wp_unslash($_POST['client_id'] ?? '')),
            'client_secret'           => $stored_secret,
            'webhook_id'              => sanitize_text_field(wp_unslash($_POST['webhook_id'] ?? '')),
            'currency'                => $currency_clean,
            'min_amount'              => max(1.00, (float) ($_POST['min_amount'] ?? 1.00)),
            'max_amount'              => max(10.00, (float) ($_POST['max_amount'] ?? 10000.00)),
            'pay_button_label'        => sanitize_text_field(wp_unslash($_POST['pay_button_label'] ?? 'Pay & Unlock Download')) ?: 'Pay & Unlock Download',
            'pay_button_color'        => $btn_color,
            'pay_button_paypal_label' => $btn_paypal_label,
            'unlock_expiry_hours'     => max(0, (int) ($_POST['unlock_expiry_hours'] ?? 72)),
        ];
        update_option(PHS_OPTION_SETTINGS, $opts);
        wp_safe_redirect(add_query_arg(['post_type' => PHS_CPT, 'page' => 'phs-paypal-settings', 'saved' => '1'], admin_url('edit.php')));
        exit;
    }

    public static function handle_save_discount(): void {
        check_admin_referer('phs_save_discount');
        if (!current_user_can('manage_options')) {
            wp_die('Permission denied.');
        }

        $res = PHS_Database::save_discount_code([
            'id'             => (int) ($_POST['discount_id'] ?? 0),
            'code'           => wp_unslash($_POST['code'] ?? ''),
            'project_id'     => (int) ($_POST['project_id'] ?? 0),
            'discount_type'  => sanitize_text_field(wp_unslash($_POST['discount_type'] ?? 'percent')),
            'discount_value' => (float) ($_POST['discount_value'] ?? 0),
            'max_uses'       => (int) ($_POST['max_uses'] ?? 0),
            'expires_at'     => sanitize_text_field(wp_unslash($_POST['expires_at'] ?? '')),
            'is_active'      => !empty($_POST['is_active']) ? 1 : 0,
            'notes'          => sanitize_text_field(wp_unslash($_POST['notes'] ?? '')),
        ]);

        if (is_wp_error($res)) {
            wp_safe_redirect(add_query_arg([
                'post_type' => PHS_CPT,
                'page'      => 'phs-discounts',
                'err'       => rawurlencode($res->get_error_message()),
            ], admin_url('edit.php')));
            exit;
        }

        wp_safe_redirect(add_query_arg(['post_type' => PHS_CPT, 'page' => 'phs-discounts', 'saved' => '1'], admin_url('edit.php')));
        exit;
    }

    public static function handle_toggle_discount(): void {
        check_admin_referer('phs_toggle_discount');
        if (!current_user_can('manage_options')) {
            wp_die('Permission denied.');
        }
        PHS_Database::toggle_discount_code((int) ($_POST['discount_id'] ?? 0));
        wp_safe_redirect(add_query_arg(['post_type' => PHS_CPT, 'page' => 'phs-discounts', 'toggled' => '1'], admin_url('edit.php')));
        exit;
    }

    public static function handle_delete_discount(): void {
        check_admin_referer('phs_delete_discount');
        if (!current_user_can('manage_options')) {
            wp_die('Permission denied.');
        }
        PHS_Database::delete_discount_code((int) ($_POST['discount_id'] ?? 0));
        wp_safe_redirect(add_query_arg(['post_type' => PHS_CPT, 'page' => 'phs-discounts', 'deleted' => '1'], admin_url('edit.php')));
        exit;
    }

    public static function handle_update_item_status(): void {
        check_admin_referer('phs_update_item_status');
        if (!current_user_can('manage_options')) {
            wp_die('Permission denied.');
        }
        $pid    = (int) ($_POST['project_id'] ?? 0);
        $itemId = (int) ($_POST['item_id'] ?? 0);
        $status = sanitize_text_field(wp_unslash($_POST['status'] ?? 'Open'));
        if ($itemId > 0 && $pid > 0 && PHS_Database::tracker_item_belongs_to_project($itemId, $pid)) {
            PHS_Database::update_tracker_status($itemId, $status);
        }
        wp_safe_redirect(add_query_arg(['post_type' => PHS_CPT, 'page' => 'phs-status', 'project_id' => $pid, 'updated' => '1'], admin_url('edit.php')));
        exit;
    }

    public static function handle_delete_item(): void {
        check_admin_referer('phs_delete_item');
        if (!current_user_can('manage_options')) {
            wp_die('Permission denied.');
        }
        $pid    = (int) ($_POST['project_id'] ?? 0);
        $itemId = (int) ($_POST['item_id'] ?? 0);
        if ($itemId > 0 && $pid > 0 && PHS_Database::tracker_item_belongs_to_project($itemId, $pid)) {
            PHS_Database::delete_tracker_item($itemId);
        }
        wp_safe_redirect(add_query_arg(['post_type' => PHS_CPT, 'page' => 'phs-status', 'project_id' => $pid, 'deleted' => '1'], admin_url('edit.php')));
        exit;
    }

    private static function csv_safe_cell($value): string {
        $str = (string) ($value ?? '');
        if ($str !== '' && preg_match('/^[\s]*[=+\-@\t\r]/', $str)) {
            return "'" . $str;
        }
        return $str;
    }

    public static function handle_export_csv(): void {
        check_admin_referer('phs_export_csv');
        if (!current_user_can('manage_options')) {
            wp_die('Permission denied.');
        }
        $pid = (int) ($_POST['project_id'] ?? 0);
        if ($pid <= 0 || get_post_type($pid) !== PHS_CPT) {
            wp_die('Invalid project.');
        }
        $rows = PHS_Database::get_project_donations_admin($pid);
        $slug = sanitize_title(get_the_title($pid) ?: ('project-' . $pid));

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="donations-' . $slug . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['ID', 'Date (UTC)', 'Donor', 'Anonymous', 'Type', 'Linked Item', 'Amount', 'Currency', 'PayPal Order ID', 'Capture ID', 'Message']);
        foreach ($rows as $r) {
            fputcsv($out, [
                $r['id'],
                $r['created_at'],
                self::csv_safe_cell($r['display_name']),
                ((int) $r['is_anonymous']) === 1 ? 'Yes' : 'No',
                $r['donation_type'],
                self::csv_safe_cell($r['tracker_title'] ?? ''),
                $r['amount'],
                $r['currency'],
                $r['paypal_order_id'],
                $r['paypal_capture_id'],
                self::csv_safe_cell($r['message']),
            ]);
        }
        fclose($out);
        exit;
    }

    public static function render_status_page(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        $detail_id = isset($_GET['project_id']) ? (int) $_GET['project_id'] : 0;
        if ($detail_id > 0 && get_post_type($detail_id) === PHS_CPT) {
            self::render_project_detail($detail_id);
            return;
        }

        $opts     = phs_get_settings();
        $currency = esc_html($opts['currency']);
        $stats    = PHS_Database::get_all_projects_admin_stats();

        $sum_raised   = 0.0;
        $sum_goal     = 0.0;
        $sum_donors   = 0;
        $sum_bugs     = 0;
        $sum_features = 0;
        $sum_dl_rev   = 0.0;
        $sum_dl_cnt   = 0;

        foreach ($stats as $s) {
            $sum_raised   += $s['raised'];
            $sum_goal     += $s['goal'];
            $sum_donors   += $s['donation_count'];
            $sum_bugs     += $s['open_bugs'];
            $sum_features += $s['open_features'];
            $sum_dl_rev   += (float) ($s['download_sales_total'] ?? 0);
            $sum_dl_cnt   += (int) ($s['download_sales_count'] ?? 0);
        }
        ?>
        <div class="wrap phs-admin-wrap">
          <h1><?php esc_html_e('Project Hub — Donations, Goals & Tracker Status', 'project-hub-suite'); ?></h1>
          <p><?php esc_html_e('Overview of funding goals, PayPal contributions, paid download unlocks, bug fix bounties, and feature sponsorships across all projects. Click any project to view transactions and manage its issue tracker.', 'project-hub-suite'); ?></p>

          <div class="phs-kpi-grid">
            <div class="phs-kpi"><span class="phs-kpi-val"><?php echo esc_html(number_format($sum_raised, 2) . ' ' . $currency); ?></span><span class="phs-kpi-lbl"><?php esc_html_e('Total Raised (Donations)', 'project-hub-suite'); ?></span></div>
            <div class="phs-kpi"><span class="phs-kpi-val"><?php echo esc_html(number_format($sum_dl_rev, 2) . ' ' . $currency); ?></span><span class="phs-kpi-lbl"><?php printf(esc_html__('Paid Downloads (%d Unlocks)', 'project-hub-suite'), (int) $sum_dl_cnt); ?></span></div>
            <div class="phs-kpi"><span class="phs-kpi-val"><?php echo esc_html(number_format($sum_goal, 2) . ' ' . $currency); ?></span><span class="phs-kpi-lbl"><?php esc_html_e('Combined Funding Goals', 'project-hub-suite'); ?></span></div>
            <div class="phs-kpi"><span class="phs-kpi-val"><?php echo (int) $sum_donors; ?></span><span class="phs-kpi-lbl"><?php esc_html_e('Verified Donations', 'project-hub-suite'); ?></span></div>
            <div class="phs-kpi"><span class="phs-kpi-val"><?php echo (int) $sum_bugs; ?> / <?php echo (int) $sum_features; ?></span><span class="phs-kpi-lbl"><?php esc_html_e('Open Bugs / Features', 'project-hub-suite'); ?></span></div>
          </div>

          <table class="widefat striped phs-admin-table">
            <thead>
              <tr>
                <th><?php esc_html_e('Project', 'project-hub-suite'); ?></th>
                <th><?php esc_html_e('Goal Progress', 'project-hub-suite'); ?></th>
                <th><?php esc_html_e('Download Sales', 'project-hub-suite'); ?></th>
                <th><?php esc_html_e('General / Bugs / Features', 'project-hub-suite'); ?></th>
                <th><?php esc_html_e('Donations', 'project-hub-suite'); ?></th>
                <th><?php esc_html_e('Open Bugs / Features', 'project-hub-suite'); ?></th>
                <th><?php esc_html_e('Actions', 'project-hub-suite'); ?></th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($stats)): ?>
                <tr><td colspan="7"><?php esc_html_e('No projects created yet. Click "Add New Project" to create your first Project Portal.', 'project-hub-suite'); ?></td></tr>
              <?php else: ?>
                <?php foreach ($stats as $s):
                    $detail_url = add_query_arg(['post_type' => PHS_CPT, 'page' => 'phs-status', 'project_id' => $s['id']], admin_url('edit.php'));
                    ?>
                    <tr>
                      <td>
                        <strong><a href="<?php echo esc_url($detail_url); ?>"><?php echo esc_html($s['title']); ?></a></strong>
                        <div class="row-actions">
                          <a href="<?php echo esc_url($detail_url); ?>"><?php esc_html_e('Fine Details', 'project-hub-suite'); ?></a> |
                          <a href="<?php echo esc_url(get_edit_post_link($s['id'])); ?>"><?php esc_html_e('Edit Page', 'project-hub-suite'); ?></a> |
                          <a href="<?php echo esc_url($s['permalink']); ?>" target="_blank"><?php esc_html_e('View Portal', 'project-hub-suite'); ?></a>
                        </div>
                      </td>
                      <td style="min-width:210px;">
                        <div><strong><?php echo esc_html(number_format($s['raised'], 2) . ' ' . $currency); ?></strong>
                          <?php if ($s['goal'] > 0): ?>
                            / <?php echo esc_html(number_format($s['goal'], 2)); ?> (<?php echo esc_html((string) $s['percent']); ?>%)
                          <?php else: ?>
                            <span style="color:#646970;">(No goal set)</span>
                          <?php endif; ?>
                        </div>
                        <?php if ($s['goal'] > 0): ?>
                          <div class="phs-admin-bar"><div style="width:<?php echo esc_attr((string) $s['percent']); ?>%;"></div></div>
                        <?php endif; ?>
                      </td>
                      <td>
                        <?php if (!empty($s['pay_enabled'])): ?>
                          <strong><?php echo esc_html(number_format((float) $s['download_sales_total'], 2) . ' ' . $currency); ?></strong><br />
                          <small><?php printf(esc_html__('%d unlocks', 'project-hub-suite'), (int) $s['download_sales_count']); ?></small>
                        <?php else: ?>
                          <span style="color:#646970;"><?php esc_html_e('Paywall Off', 'project-hub-suite'); ?></span>
                        <?php endif; ?>
                      </td>
                      <td>
                        General: <strong><?php echo esc_html(number_format($s['general_total'], 2)); ?></strong><br />
                        Bugs: <strong><?php echo esc_html(number_format($s['bug_total'], 2)); ?></strong> &bull;
                        Features: <strong><?php echo esc_html(number_format($s['feature_total'], 2)); ?></strong>
                      </td>
                      <td><strong><?php echo (int) $s['donation_count']; ?></strong></td>
                      <td>
                        <span class="phs-pill-bug"><?php echo (int) $s['open_bugs']; ?> Bugs</span>
                        <span class="phs-pill-feat"><?php echo (int) $s['open_features']; ?> Features</span>
                      </td>
                      <td>
                        <a class="button button-primary" href="<?php echo esc_url($detail_url); ?>"><?php esc_html_e('Inspect Details →', 'project-hub-suite'); ?></a>
                      </td>
                    </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
        <?php
    }

    private static function render_project_detail(int $project_id): void {
        $opts      = phs_get_settings();
        $currency  = esc_html($opts['currency']);
        $summary   = PHS_Database::get_project_summary($project_id);
        $donations = PHS_Database::get_project_donations_admin($project_id);
        $unlocks   = PHS_Database::get_project_unlocks_admin($project_id);
        $items     = PHS_Database::get_project_tracker_admin($project_id);
        $back_url  = add_query_arg(['post_type' => PHS_CPT, 'page' => 'phs-status'], admin_url('edit.php'));
        $statuses  = ['Open', 'In Progress', 'Planned', 'Fixed', 'Completed', 'Closed'];
        ?>
        <div class="wrap phs-admin-wrap">
          <p><a href="<?php echo esc_url($back_url); ?>">&larr; <?php esc_html_e('Back to All Projects Status', 'project-hub-suite'); ?></a></p>
          <h1><?php echo esc_html(get_the_title($project_id)); ?> &mdash; <?php esc_html_e('Detailed Donations & Tracker', 'project-hub-suite'); ?></h1>

          <?php if (!empty($_GET['updated'])): ?>
            <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Tracker item status updated.', 'project-hub-suite'); ?></p></div>
          <?php elseif (!empty($_GET['deleted'])): ?>
            <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Tracker item deleted.', 'project-hub-suite'); ?></p></div>
          <?php endif; ?>

          <div class="phs-kpi-grid">
            <div class="phs-kpi"><span class="phs-kpi-val"><?php echo esc_html(number_format($summary['total_raised'], 2) . ' ' . $currency); ?></span><span class="phs-kpi-lbl"><?php esc_html_e('Total Raised', 'project-hub-suite'); ?></span></div>
            <div class="phs-kpi"><span class="phs-kpi-val"><?php echo $summary['goal_amount'] > 0 ? esc_html(number_format($summary['goal_amount'], 2) . ' ' . $currency . ' (' . $summary['goal_percent'] . '%)') : '—'; ?></span><span class="phs-kpi-lbl"><?php esc_html_e('Funding Goal', 'project-hub-suite'); ?></span></div>
            <div class="phs-kpi"><span class="phs-kpi-val"><?php echo (int) $summary['donation_count']; ?></span><span class="phs-kpi-lbl"><?php esc_html_e('Transactions', 'project-hub-suite'); ?></span></div>
            <div class="phs-kpi"><span class="phs-kpi-val"><?php echo (int) $summary['bug_count']; ?> / <?php echo (int) $summary['feature_count']; ?></span><span class="phs-kpi-lbl"><?php esc_html_e('Bugs / Feature Requests', 'project-hub-suite'); ?></span></div>
          </div>

          <div style="display:flex; justify-content:space-between; align-items:center; margin: 18px 0 8px;">
            <h2 style="margin:0;"><?php esc_html_e('Verified PayPal Transactions', 'project-hub-suite'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
              <?php wp_nonce_field('phs_export_csv'); ?>
              <input type="hidden" name="action" value="phs_export_csv" />
              <input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>" />
              <button type="submit" class="button button-secondary"><?php esc_html_e('Export Transactions CSV', 'project-hub-suite'); ?></button>
            </form>
          </div>

          <table class="widefat striped phs-admin-table" style="margin-bottom:26px;">
            <thead>
              <tr>
                <th>Date (UTC)</th>
                <th>Donor</th>
                <th>Purpose</th>
                <th>Linked Issue / Feature</th>
                <th>Amount</th>
                <th>PayPal Order / Capture</th>
                <th>Note</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($donations)): ?>
                <tr><td colspan="7"><?php esc_html_e('No donations recorded for this project yet.', 'project-hub-suite'); ?></td></tr>
              <?php else: ?>
                <?php foreach ($donations as $d): ?>
                  <tr>
                    <td><?php echo esc_html((string) $d['created_at']); ?></td>
                    <td>
                      <strong><?php echo esc_html((string) $d['display_name']); ?></strong>
                      <?php if (((int) $d['is_anonymous']) === 1): ?>
                        <span class="phs-pill-anon">Anonymous</span>
                      <?php elseif (!empty($d['payer_email'])): ?>
                        <br /><small><?php echo esc_html((string) $d['payer_email']); ?></small>
                      <?php endif; ?>
                    </td>
                    <td><code><?php echo esc_html((string) $d['donation_type']); ?></code></td>
                    <td><?php echo !empty($d['tracker_title']) ? esc_html('#' . $d['tracker_item_id'] . ': ' . $d['tracker_title']) : '—'; ?></td>
                    <td><strong style="color:#15803d;"><?php echo esc_html(number_format((float) $d['amount'], 2) . ' ' . $d['currency']); ?></strong></td>
                    <td><code><?php echo esc_html((string) $d['paypal_order_id']); ?></code><br /><small><?php echo esc_html((string) $d['paypal_capture_id']); ?></small></td>
                    <td><?php echo esc_html((string) $d['message']); ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>

          <h2><?php esc_html_e('Paid Downloads & Discount Code Unlocks', 'project-hub-suite'); ?></h2>
          <table class="widefat striped phs-admin-table" style="margin-bottom:26px;">
            <thead>
              <tr>
                <th>Date (UTC)</th>
                <th>Buyer</th>
                <th>Mode / Sale</th>
                <th>Base Price</th>
                <th>Discount Code</th>
                <th>Final Paid</th>
                <th>Access Expires</th>
                <th>PayPal Order / Capture</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($unlocks)): ?>
                <tr><td colspan="8"><?php esc_html_e('No paywalled download unlocks recorded for this project yet.', 'project-hub-suite'); ?></td></tr>
              <?php else: ?>
                <?php foreach ($unlocks as $u): ?>
                  <tr>
                    <td><?php echo esc_html((string) $u['created_at']); ?></td>
                    <td>
                      <strong><?php echo esc_html((string) ($u['buyer_name'] ?: 'Guest')); ?></strong>
                      <?php if (!empty($u['buyer_email'])): ?>
                        <br /><small><?php echo esc_html((string) $u['buyer_email']); ?></small>
                      <?php endif; ?>
                    </td>
                    <td>
                      <code><?php echo esc_html((string) $u['pricing_mode']); ?></code>
                      <?php if (((int) $u['sale_applied']) === 1): ?>
                        <span class="phs-pill-sale">SALE</span>
                      <?php endif; ?>
                    </td>
                    <td><?php echo esc_html(number_format((float) $u['base_price'], 2) . ' ' . $u['currency']); ?></td>
                    <td>
                      <?php if (!empty($u['discount_code'])): ?>
                        <code><?php echo esc_html((string) $u['discount_code']); ?></code>
                        (-<?php echo esc_html(number_format((float) $u['discount_amount'], 2)); ?>)
                      <?php else: ?>
                        &mdash;
                      <?php endif; ?>
                    </td>
                    <td>
                      <?php if ((float) $u['final_amount'] <= 0): ?>
                        <span class="phs-pill-free">FREE</span>
                      <?php else: ?>
                        <strong style="color:#15803d;"><?php echo esc_html(number_format((float) $u['final_amount'], 2) . ' ' . $u['currency']); ?></strong>
                      <?php endif; ?>
                    </td>
                    <td>
                      <?php if (!empty($u['revoked_at'])): ?>
                        <span class="phs-pill-bug"><?php esc_html_e('Revoked', 'project-hub-suite'); ?></span>
                      <?php elseif (empty($u['expires_at'])): ?>
                        <span class="phs-pill-free"><?php esc_html_e('Lifetime', 'project-hub-suite'); ?></span>
                      <?php else: ?>
                        <?php echo esc_html((string) $u['expires_at']); ?>
                      <?php endif; ?>
                    </td>
                    <td>
                      <?php if (!empty($u['paypal_order_id'])): ?>
                        <code><?php echo esc_html((string) $u['paypal_order_id']); ?></code><br />
                        <small><?php echo esc_html((string) $u['paypal_capture_id']); ?></small>
                      <?php else: ?>
                        <span style="color:#646970;">Free / Code Unlock</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>

          <h2><?php esc_html_e('Issue Tracker & Feature Requests Management', 'project-hub-suite'); ?></h2>
          <table class="widefat striped phs-admin-table">
            <thead>
              <tr>
                <th>ID / Type</th>
                <th>Title &amp; Description</th>
                <th>Author</th>
                <th>Votes</th>
                <th>Backed Bounty</th>
                <th>Status</th>
                <th>Delete</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($items)): ?>
                <tr><td colspan="7"><?php esc_html_e('No bugs or feature requests submitted for this project yet.', 'project-hub-suite'); ?></td></tr>
              <?php else: ?>
                <?php foreach ($items as $it): ?>
                  <tr>
                    <td>
                      #<?php echo (int) $it['id']; ?><br />
                      <span class="<?php echo $it['item_type'] === 'bug' ? 'phs-pill-bug' : 'phs-pill-feat'; ?>">
                        <?php echo $it['item_type'] === 'bug' ? 'Bug' : 'Feature'; ?>
                      </span>
                    </td>
                    <td>
                      <strong><?php echo esc_html((string) $it['title']); ?></strong>
                      <small>(<?php echo esc_html((string) $it['category'] . ' / ' . $it['priority']); ?>)</small>
                      <p style="margin:4px 0 0; color:#50575e;"><?php echo esc_html((string) $it['description']); ?></p>
                    </td>
                    <td><?php echo esc_html((string) $it['author_name']); ?></td>
                    <td><strong><?php echo (int) $it['votes']; ?></strong></td>
                    <td><strong style="color:#15803d;"><?php echo esc_html(number_format((float) $it['backed_amount'], 2) . ' ' . $currency); ?></strong></td>
                    <td>
                      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex; gap:4px; align-items:center;">
                        <?php wp_nonce_field('phs_update_item_status'); ?>
                        <input type="hidden" name="action" value="phs_update_item_status" />
                        <input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>" />
                        <input type="hidden" name="item_id" value="<?php echo (int) $it['id']; ?>" />
                        <select name="status">
                          <?php foreach ($statuses as $st): ?>
                            <option value="<?php echo esc_attr($st); ?>" <?php selected($it['status'], $st); ?>><?php echo esc_html($st); ?></option>
                          <?php endforeach; ?>
                        </select>
                        <button type="submit" class="button button-small">Save</button>
                      </form>
                    </td>
                    <td>
                      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Delete this item permanently?');">
                        <?php wp_nonce_field('phs_delete_item'); ?>
                        <input type="hidden" name="action" value="phs_delete_item" />
                        <input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>" />
                        <input type="hidden" name="item_id" value="<?php echo (int) $it['id']; ?>" />
                        <button type="submit" class="button button-small button-link-delete">Delete</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
        <?php
    }

    public static function render_discounts_page(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        $opts     = phs_get_settings();
        $currency = esc_html($opts['currency']);
        $codes    = PHS_Database::get_discount_codes();
        $projects = get_posts([
            'post_type'      => PHS_CPT,
            'post_status'    => ['publish', 'draft', 'private'],
            'posts_per_page' => 200,
            'orderby'        => 'title',
            'order'          => 'ASC',
        ]);
        $proj_map = [];
        foreach ($projects as $p) {
            $proj_map[$p->ID] = get_the_title($p->ID);
        }

        $edit_id  = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
        $editing  = $edit_id > 0 ? PHS_Database::get_discount_code_by_id($edit_id) : null;
        $page_url = add_query_arg(['post_type' => PHS_CPT, 'page' => 'phs-discounts'], admin_url('edit.php'));

        $exp_input = '';
        if ($editing && !empty($editing['expires_at'])) {
            $ts = strtotime((string) $editing['expires_at'] . ' UTC');
            if ($ts !== false) {
                $exp_input = gmdate('Y-m-d\TH:i', $ts);
            }
        }
        ?>
        <div class="wrap phs-admin-wrap">
          <h1><?php esc_html_e('Project Hub — Discount Codes', 'project-hub-suite'); ?></h1>
          <p><?php esc_html_e('Create discount codes for paywalled downloads. Set percentage off (up to 100% free), fixed amount off, or 100% Free waivers, and limit total uses per code.', 'project-hub-suite'); ?></p>

          <?php if (!empty($_GET['saved'])): ?>
            <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Discount code saved.', 'project-hub-suite'); ?></p></div>
          <?php elseif (!empty($_GET['toggled'])): ?>
            <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Discount code status updated.', 'project-hub-suite'); ?></p></div>
          <?php elseif (!empty($_GET['deleted'])): ?>
            <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Discount code deleted.', 'project-hub-suite'); ?></p></div>
          <?php elseif (!empty($_GET['err'])): ?>
            <div class="notice notice-error is-dismissible"><p><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['err']))); ?></p></div>
          <?php endif; ?>

          <div class="phs-admin-card">
            <h2 style="margin-top:0;"><?php echo $editing ? esc_html__('Edit Discount Code', 'project-hub-suite') : esc_html__('Create New Discount Code', 'project-hub-suite'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
              <?php wp_nonce_field('phs_save_discount'); ?>
              <input type="hidden" name="action" value="phs_save_discount" />
              <input type="hidden" name="discount_id" value="<?php echo $editing ? (int) $editing['id'] : 0; ?>" />

              <div class="phs-form-grid">
                <div>
                  <label for="phs_disc_code"><strong><?php esc_html_e('Code (min 8 chars)', 'project-hub-suite'); ?></strong></label>
                  <input id="phs_disc_code" name="code" type="text" required minlength="8" maxlength="64" style="width:100%; text-transform:uppercase;"
                         value="<?php echo $editing ? esc_attr((string) $editing['code']) : ''; ?>" placeholder="e.g. LAUNCH2026 or VIPFREE99" />
                </div>

                <div>
                  <label for="phs_disc_proj"><strong><?php esc_html_e('Applies To Project', 'project-hub-suite'); ?></strong></label>
                  <select id="phs_disc_proj" name="project_id" style="width:100%;">
                    <option value="0"><?php esc_html_e('All Projects', 'project-hub-suite'); ?></option>
                    <?php foreach ($projects as $p): ?>
                      <option value="<?php echo (int) $p->ID; ?>" <?php selected($editing ? (int) $editing['project_id'] : 0, (int) $p->ID); ?>>
                        <?php echo esc_html(get_the_title($p->ID)); ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </div>

                <div>
                  <label for="phs_disc_type"><strong><?php esc_html_e('Discount Type', 'project-hub-suite'); ?></strong></label>
                  <select id="phs_disc_type" name="discount_type" style="width:100%;">
                    <option value="percent" <?php selected($editing ? (string) $editing['discount_type'] : 'percent', 'percent'); ?>><?php esc_html_e('Percentage Off (%) — up to 100% Free', 'project-hub-suite'); ?></option>
                    <option value="fixed" <?php selected($editing ? (string) $editing['discount_type'] : '', 'fixed'); ?>><?php printf(esc_html__('Fixed Amount Off (%s)', 'project-hub-suite'), $currency); ?></option>
                    <option value="free" <?php selected($editing ? (string) $editing['discount_type'] : '', 'free'); ?>><?php esc_html_e('100% Free (Full Waiver)', 'project-hub-suite'); ?></option>
                  </select>
                </div>

                <div id="phs_disc_val_wrap">
                  <label for="phs_disc_val"><strong><?php esc_html_e('Amount Off (% or Currency)', 'project-hub-suite'); ?></strong></label>
                  <input id="phs_disc_val" name="discount_value" type="number" step="0.01" min="0" style="width:100%;"
                         value="<?php echo $editing ? esc_attr(number_format((float) $editing['discount_value'], 2, '.', '')) : '25.00'; ?>" />
                </div>

                <div>
                  <label for="phs_disc_max"><strong><?php esc_html_e('Max Uses (0 = Unlimited)', 'project-hub-suite'); ?></strong></label>
                  <input id="phs_disc_max" name="max_uses" type="number" step="1" min="0" style="width:100%;"
                         value="<?php echo $editing ? (int) $editing['max_uses'] : 0; ?>" />
                </div>

                <div>
                  <label for="phs_disc_exp"><strong><?php esc_html_e('Expires (UTC, Optional)', 'project-hub-suite'); ?></strong></label>
                  <input id="phs_disc_exp" name="expires_at" type="datetime-local" style="width:100%;" value="<?php echo esc_attr($exp_input); ?>" />
                </div>
              </div>

              <div style="margin-top:12px; display:flex; gap:16px; align-items:center; flex-wrap:wrap;">
                <div style="flex:1; min-width:240px;">
                  <label for="phs_disc_notes"><strong><?php esc_html_e('Admin Notes (optional)', 'project-hub-suite'); ?></strong></label>
                  <input id="phs_disc_notes" name="notes" type="text" maxlength="255" style="width:100%;"
                         value="<?php echo $editing ? esc_attr((string) $editing['notes']) : ''; ?>" placeholder="e.g. Sent to beta testers" />
                </div>
                <label style="display:flex; align-items:center; gap:6px; margin-top:18px; cursor:pointer;">
                  <input name="is_active" type="checkbox" value="1" <?php checked($editing ? ((int) $editing['is_active']) === 1 : true); ?> />
                  <strong><?php esc_html_e('Active', 'project-hub-suite'); ?></strong>
                </label>
              </div>

              <p style="margin-top:14px;">
                <button type="submit" class="button button-primary">
                  <?php echo $editing ? esc_html__('Update Discount Code', 'project-hub-suite') : esc_html__('Create Discount Code', 'project-hub-suite'); ?>
                </button>
                <?php if ($editing): ?>
                  <a href="<?php echo esc_url($page_url); ?>" class="button"><?php esc_html_e('Cancel Edit', 'project-hub-suite'); ?></a>
                <?php endif; ?>
              </p>
            </form>
          </div>

          <script>
            (function(){
              var sel = document.getElementById('phs_disc_type');
              var wrap = document.getElementById('phs_disc_val_wrap');
              function sync(){ if (sel && wrap) wrap.style.display = sel.value === 'free' ? 'none' : 'block'; }
              if (sel) { sel.addEventListener('change', sync); sync(); }
            })();
          </script>

          <h2><?php esc_html_e('Existing Discount Codes', 'project-hub-suite'); ?></h2>
          <table class="widefat striped phs-admin-table">
            <thead>
              <tr>
                <th><?php esc_html_e('Code', 'project-hub-suite'); ?></th>
                <th><?php esc_html_e('Applies To', 'project-hub-suite'); ?></th>
                <th><?php esc_html_e('Discount', 'project-hub-suite'); ?></th>
                <th><?php esc_html_e('Uses', 'project-hub-suite'); ?></th>
                <th><?php esc_html_e('Expires (UTC)', 'project-hub-suite'); ?></th>
                <th><?php esc_html_e('Status', 'project-hub-suite'); ?></th>
                <th><?php esc_html_e('Notes', 'project-hub-suite'); ?></th>
                <th><?php esc_html_e('Actions', 'project-hub-suite'); ?></th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($codes)): ?>
                <tr><td colspan="8"><?php esc_html_e('No discount codes created yet.', 'project-hub-suite'); ?></td></tr>
              <?php else: ?>
                <?php foreach ($codes as $c):
                    $cid        = (int) $c['id'];
                    $pid        = (int) $c['project_id'];
                    $max_uses   = (int) $c['max_uses'];
                    $used       = (int) $c['used_count'];
                    $is_active  = ((int) $c['is_active']) === 1;
                    $is_expired = !empty($c['expires_at']) && strtotime((string) $c['expires_at'] . ' UTC') < time();
                    $is_exhaust = $max_uses > 0 && $used >= $max_uses;

                    if (!$is_active) {
                        $status_badge = '<span class="phs-pill-anon">Disabled</span>';
                    } elseif ($is_expired) {
                        $status_badge = '<span class="phs-pill-bug">Expired</span>';
                    } elseif ($is_exhaust) {
                        $status_badge = '<span class="phs-pill-bug">Exhausted</span>';
                    } else {
                        $status_badge = '<span class="phs-pill-free">Active</span>';
                    }

                    if ($c['discount_type'] === 'free' || ($c['discount_type'] === 'percent' && (float) $c['discount_value'] >= 100)) {
                        $disc_txt = '100% OFF (Free)';
                    } elseif ($c['discount_type'] === 'percent') {
                        $disc_txt = rtrim(rtrim(number_format((float) $c['discount_value'], 2, '.', ''), '0'), '.') . '% OFF';
                    } else {
                        $disc_txt = number_format((float) $c['discount_value'], 2) . ' ' . $currency . ' OFF';
                    }
                    $edit_link = add_query_arg(['post_type' => PHS_CPT, 'page' => 'phs-discounts', 'edit' => $cid], admin_url('edit.php'));
                    ?>
                    <tr>
                      <td><code style="font-size:13px; font-weight:700;"><?php echo esc_html((string) $c['code']); ?></code></td>
                      <td><?php echo $pid > 0 ? esc_html($proj_map[$pid] ?? ('Project #' . $pid)) : esc_html__('All Projects', 'project-hub-suite'); ?></td>
                      <td><strong><?php echo esc_html($disc_txt); ?></strong></td>
                      <td><strong><?php echo $used; ?></strong> / <?php echo $max_uses > 0 ? $max_uses : '&infin;'; ?></td>
                      <td><?php echo !empty($c['expires_at']) ? esc_html((string) $c['expires_at']) : '&mdash;'; ?></td>
                      <td><?php echo wp_kses_post($status_badge); ?></td>
                      <td><?php echo esc_html((string) $c['notes']); ?></td>
                      <td style="white-space:nowrap;">
                        <a href="<?php echo esc_url($edit_link); ?>" class="button button-small"><?php esc_html_e('Edit', 'project-hub-suite'); ?></a>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;">
                          <?php wp_nonce_field('phs_toggle_discount'); ?>
                          <input type="hidden" name="action" value="phs_toggle_discount" />
                          <input type="hidden" name="discount_id" value="<?php echo $cid; ?>" />
                          <button type="submit" class="button button-small"><?php echo $is_active ? esc_html__('Disable', 'project-hub-suite') : esc_html__('Enable', 'project-hub-suite'); ?></button>
                        </form>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;" onsubmit="return confirm('Delete this discount code permanently?');">
                          <?php wp_nonce_field('phs_delete_discount'); ?>
                          <input type="hidden" name="action" value="phs_delete_discount" />
                          <input type="hidden" name="discount_id" value="<?php echo $cid; ?>" />
                          <button type="submit" class="button button-small button-link-delete"><?php esc_html_e('Delete', 'project-hub-suite'); ?></button>
                        </form>
                      </td>
                    </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
        <?php
    }

    public static function render_paypal_settings_page(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        $opts = phs_get_settings();
        ?>
        <div class="wrap">
          <h1><?php esc_html_e('Project Hub — PayPal & Pay Button Settings', 'project-hub-suite'); ?></h1>
          <?php if (!empty($_GET['saved'])): ?>
            <div class="notice notice-success is-dismissible"><p><?php esc_html_e('PayPal & Pay Button settings saved.', 'project-hub-suite'); ?></p></div>
          <?php endif; ?>
          <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('phs_save_paypal'); ?>
            <input type="hidden" name="action" value="phs_save_paypal" />

            <h2><?php esc_html_e('PayPal Orders v2 Credentials', 'project-hub-suite'); ?></h2>
            <table class="form-table" role="presentation">
              <tr>
                <th scope="row"><label for="phs_env">Environment</label></th>
                <td>
                  <select id="phs_env" name="environment">
                    <option value="sandbox" <?php selected($opts['environment'], 'sandbox'); ?>>Sandbox (Testing)</option>
                    <option value="live" <?php selected($opts['environment'], 'live'); ?>>Live (Production)</option>
                  </select>
                </td>
              </tr>
              <tr>
                <th scope="row"><label for="phs_cid">PayPal Client ID</label></th>
                <td><input id="phs_cid" name="client_id" type="text" class="regular-text" value="<?php echo esc_attr($opts['client_id']); ?>" /></td>
              </tr>
              <tr>
                <th scope="row"><label for="phs_sec">PayPal Client Secret</label></th>
                <td>
                  <?php if (defined('PHS_PAYPAL_CLIENT_SECRET') && PHS_PAYPAL_CLIENT_SECRET !== ''): ?>
                    <p class="description"><strong><?php esc_html_e('Managed via PHS_PAYPAL_CLIENT_SECRET constant in wp-config.php.', 'project-hub-suite'); ?></strong></p>
                  <?php else: ?>
                    <input id="phs_sec" name="client_secret" type="password" class="regular-text" value="" placeholder="<?php echo $opts['client_secret'] !== '' ? '•••••••• (saved — leave blank to keep)' : 'Enter PayPal Client Secret'; ?>" autocomplete="new-password" />
                    <p class="description"><?php esc_html_e('Tip: You can also define PHS_PAYPAL_CLIENT_SECRET in wp-config.php to avoid storing the secret in the database.', 'project-hub-suite'); ?></p>
                  <?php endif; ?>
                </td>
              </tr>
              <tr>
                <th scope="row"><label for="phs_wh_id"><?php esc_html_e('PayPal Webhook ID', 'project-hub-suite'); ?></label></th>
                <td>
                  <input id="phs_wh_id" name="webhook_id" type="text" class="regular-text" value="<?php echo esc_attr((string) ($opts['webhook_id'] ?? '')); ?>" placeholder="e.g. 5B824912AB123456C" />
                  <p class="description">
                    <?php
                    printf(
                        esc_html__('Optional. Register %s in your PayPal app (subscribe to PAYMENT.CAPTURE.REFUNDED, PAYMENT.CAPTURE.REVERSED, PAYMENT.CAPTURE.COMPLETED) to automatically revoke download access on refunds or chargebacks.', 'project-hub-suite'),
                        '<code>' . esc_html(rest_url('project-hub/v1/paypal-webhook')) . '</code>'
                    );
                    ?>
                  </p>
                </td>
              </tr>
              <tr>
                <th scope="row"><label for="phs_cur">Currency (ISO-4217)</label></th>
                <td><input id="phs_cur" name="currency" type="text" class="small-text" maxlength="3" value="<?php echo esc_attr($opts['currency']); ?>" /></td>
              </tr>
              <tr>
                <th scope="row"><label for="phs_min">Min / Max Donation</label></th>
                <td>
                  <input id="phs_min" name="min_amount" type="number" step="0.01" min="1" class="small-text" value="<?php echo esc_attr((string) $opts['min_amount']); ?>" />
                  &ndash;
                  <input id="phs_max" name="max_amount" type="number" step="0.01" min="10" class="small-text" value="<?php echo esc_attr((string) $opts['max_amount']); ?>" />
                </td>
              </tr>
            </table>

            <h2><?php esc_html_e('Pay Button & Gated Download Defaults', 'project-hub-suite'); ?></h2>
            <p class="description"><?php esc_html_e('Configure the default Pay Button style and download unlock behavior. Set each project\'s hidden download URL, Set Price vs Pay What You Want mode, and Sales inside that Project\'s editor screen.', 'project-hub-suite'); ?></p>
            <table class="form-table" role="presentation">
              <tr>
                <th scope="row"><label for="phs_pay_btn_lbl"><?php esc_html_e('Default Pay / Unlock Button Label', 'project-hub-suite'); ?></label></th>
                <td><input id="phs_pay_btn_lbl" name="pay_button_label" type="text" class="regular-text" value="<?php echo esc_attr((string) $opts['pay_button_label']); ?>" /></td>
              </tr>
              <tr>
                <th scope="row"><label for="phs_pay_btn_col"><?php esc_html_e('PayPal Button Color', 'project-hub-suite'); ?></label></th>
                <td>
                  <select id="phs_pay_btn_col" name="pay_button_color">
                    <option value="gold" <?php selected($opts['pay_button_color'], 'gold'); ?>>Gold</option>
                    <option value="blue" <?php selected($opts['pay_button_color'], 'blue'); ?>>Blue</option>
                    <option value="silver" <?php selected($opts['pay_button_color'], 'silver'); ?>>Silver</option>
                    <option value="white" <?php selected($opts['pay_button_color'], 'white'); ?>>White</option>
                    <option value="black" <?php selected($opts['pay_button_color'], 'black'); ?>>Black</option>
                  </select>
                </td>
              </tr>
              <tr>
                <th scope="row"><label for="phs_pay_btn_ppl"><?php esc_html_e('PayPal Button Action Label', 'project-hub-suite'); ?></label></th>
                <td>
                  <select id="phs_pay_btn_ppl" name="pay_button_paypal_label">
                    <option value="pay" <?php selected($opts['pay_button_paypal_label'], 'pay'); ?>>Pay with PayPal</option>
                    <option value="buynow" <?php selected($opts['pay_button_paypal_label'], 'buynow'); ?>>Buy Now</option>
                    <option value="checkout" <?php selected($opts['pay_button_paypal_label'], 'checkout'); ?>>PayPal Checkout</option>
                    <option value="paypal" <?php selected($opts['pay_button_paypal_label'], 'paypal'); ?>>PayPal</option>
                  </select>
                </td>
              </tr>
              <tr>
                <th scope="row"><label for="phs_unl_exp"><?php esc_html_e('Download Unlock Session Duration (Hours)', 'project-hub-suite'); ?></label></th>
                <td>
                  <input id="phs_unl_exp" name="unlock_expiry_hours" type="number" step="1" min="0" class="small-text" value="<?php echo (int) $opts['unlock_expiry_hours']; ?>" />
                  <p class="description"><?php esc_html_e('How long a buyer\'s browser unlock token stays valid (0 = never expires).', 'project-hub-suite'); ?></p>
                </td>
              </tr>
            </table>
            <?php submit_button(__('Save Settings', 'project-hub-suite')); ?>
          </form>
        </div>
        <?php
    }
}
