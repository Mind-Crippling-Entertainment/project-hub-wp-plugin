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
            __('PayPal Settings', 'project-hub-suite'),
            __('PayPal Settings', 'project-hub-suite'),
            'manage_options',
            'phs-paypal-settings',
            [__CLASS__, 'render_paypal_settings_page']
        );
    }

    public static function enqueue_admin_css(string $hook): void {
        if (str_contains($hook, 'phs-status') || str_contains($hook, 'phs-paypal-settings')) {
            wp_enqueue_style('phs-admin', PHS_PLUGIN_URL . 'assets/css/phs-admin.css', [], PHS_VERSION);
        }
    }

    public static function handle_save_paypal(): void {
        check_admin_referer('phs_save_paypal');
        if (!current_user_can('manage_options')) {
            wp_die('Permission denied.');
        }
        $prev      = phs_get_settings();
        $newSecret = sanitize_text_field(wp_unslash($_POST['client_secret'] ?? ''));
        $opts = [
            'environment'   => (($_POST['environment'] ?? 'sandbox') === 'live') ? 'live' : 'sandbox',
            'client_id'     => sanitize_text_field(wp_unslash($_POST['client_id'] ?? '')),
            'client_secret' => $newSecret !== '' ? $newSecret : (string) ($prev['client_secret'] ?? ''),
            'currency'      => strtoupper(preg_replace('/[^A-Za-z]/', '', (string) ($_POST['currency'] ?? 'USD')) ?: 'USD'),
            'min_amount'    => max(1.00, (float) ($_POST['min_amount'] ?? 1.00)),
            'max_amount'    => max(10.00, (float) ($_POST['max_amount'] ?? 10000.00)),
        ];
        update_option(PHS_OPTION_SETTINGS, $opts);
        wp_safe_redirect(add_query_arg(['post_type' => PHS_CPT, 'page' => 'phs-paypal-settings', 'saved' => '1'], admin_url('edit.php')));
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
        if ($itemId > 0) {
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
        if ($itemId > 0) {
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
        if ($detail_id > 0) {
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

        foreach ($stats as $s) {
            $sum_raised   += $s['raised'];
            $sum_goal     += $s['goal'];
            $sum_donors   += $s['donation_count'];
            $sum_bugs     += $s['open_bugs'];
            $sum_features += $s['open_features'];
        }
        ?>
        <div class="wrap phs-admin-wrap">
          <h1><?php esc_html_e('Project Hub — Donations, Goals & Tracker Status', 'project-hub-suite'); ?></h1>
          <p><?php esc_html_e('Overview of funding goals, PayPal contributions, bug fix bounties, and feature sponsorships across all projects. Click any project to view transactions and manage its issue tracker.', 'project-hub-suite'); ?></p>

          <div class="phs-kpi-grid">
            <div class="phs-kpi"><span class="phs-kpi-val"><?php echo esc_html(number_format($sum_raised, 2) . ' ' . $currency); ?></span><span class="phs-kpi-lbl"><?php esc_html_e('Total Raised (All Projects)', 'project-hub-suite'); ?></span></div>
            <div class="phs-kpi"><span class="phs-kpi-val"><?php echo esc_html(number_format($sum_goal, 2) . ' ' . $currency); ?></span><span class="phs-kpi-lbl"><?php esc_html_e('Combined Funding Goals', 'project-hub-suite'); ?></span></div>
            <div class="phs-kpi"><span class="phs-kpi-val"><?php echo (int) $sum_donors; ?></span><span class="phs-kpi-lbl"><?php esc_html_e('Verified Donations', 'project-hub-suite'); ?></span></div>
            <div class="phs-kpi"><span class="phs-kpi-val"><?php echo (int) $sum_bugs; ?></span><span class="phs-kpi-lbl"><?php esc_html_e('Open Bugs / Issues', 'project-hub-suite'); ?></span></div>
            <div class="phs-kpi"><span class="phs-kpi-val"><?php echo (int) $sum_features; ?></span><span class="phs-kpi-lbl"><?php esc_html_e('Open Feature Requests', 'project-hub-suite'); ?></span></div>
          </div>

          <table class="widefat striped phs-admin-table">
            <thead>
              <tr>
                <th><?php esc_html_e('Project', 'project-hub-suite'); ?></th>
                <th><?php esc_html_e('Goal Progress', 'project-hub-suite'); ?></th>
                <th><?php esc_html_e('General / Bugs / Features', 'project-hub-suite'); ?></th>
                <th><?php esc_html_e('Donations', 'project-hub-suite'); ?></th>
                <th><?php esc_html_e('Open Bugs / Features', 'project-hub-suite'); ?></th>
                <th><?php esc_html_e('Actions', 'project-hub-suite'); ?></th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($stats)): ?>
                <tr><td colspan="6"><?php esc_html_e('No projects created yet. Click "Add New Project" to create your first Project Portal.', 'project-hub-suite'); ?></td></tr>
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

    public static function render_paypal_settings_page(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        $opts = phs_get_settings();
        ?>
        <div class="wrap">
          <h1><?php esc_html_e('Project Hub — PayPal Orders v2 Settings', 'project-hub-suite'); ?></h1>
          <?php if (!empty($_GET['saved'])): ?>
            <div class="notice notice-success is-dismissible"><p><?php esc_html_e('PayPal settings saved.', 'project-hub-suite'); ?></p></div>
          <?php endif; ?>
          <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('phs_save_paypal'); ?>
            <input type="hidden" name="action" value="phs_save_paypal" />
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
                  <input id="phs_sec" name="client_secret" type="password" class="regular-text" value="" placeholder="<?php echo $opts['client_secret'] !== '' ? '•••••••• (saved — leave blank to keep)' : 'Enter PayPal Client Secret'; ?>" autocomplete="new-password" />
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
            <?php submit_button(__('Save PayPal Settings', 'project-hub-suite')); ?>
          </form>
        </div>
        <?php
    }
}
