<?php
/**
 * Custom Post Type `phs_project` and Structured Project Portal Meta Boxes.
 *
 * @package PHS
 */

if (!defined('ABSPATH')) {
    exit;
}

class PHS_CPT {

    public static function init(): void {
        add_action('init', [__CLASS__, 'register_post_type']);
        add_action('add_meta_boxes', [__CLASS__, 'add_meta_boxes']);
        add_action('save_post_' . PHS_CPT, [__CLASS__, 'save_meta_boxes'], 10, 2);
    }

    public static function register_post_type(): void {
        register_post_type(PHS_CPT, [
            'labels' => [
                'name'               => __('Projects', 'project-hub-suite'),
                'singular_name'      => __('Project', 'project-hub-suite'),
                'add_new'            => __('Add New Project', 'project-hub-suite'),
                'add_new_item'       => __('Add New Project Page', 'project-hub-suite'),
                'edit_item'          => __('Edit Project Page', 'project-hub-suite'),
                'new_item'           => __('New Project', 'project-hub-suite'),
                'view_item'          => __('View Project Page', 'project-hub-suite'),
                'search_items'       => __('Search Projects', 'project-hub-suite'),
                'not_found'          => __('No projects found.', 'project-hub-suite'),
                'menu_name'          => __('Project Hub', 'project-hub-suite'),
            ],
            'public'        => true,
            'has_archive'   => true,
            'rewrite'       => ['slug' => 'projects', 'with_front' => false],
            'show_in_rest'  => true,
            'menu_icon'     => 'dashicons-portfolio',
            'menu_position' => 26,
            'supports'      => ['title', 'editor', 'thumbnail', 'excerpt', 'comments'],
        ]);
    }

    public static function add_meta_boxes(): void {
        add_meta_box(
            'phs_project_settings',
            __('Project Hub Portal Fields (Manifest, Goal, Links & Cards)', 'project-hub-suite'),
            [__CLASS__, 'render_meta_box'],
            PHS_CPT,
            'normal',
            'high'
        );

        add_meta_box(
            'phs_project_paywall',
            __('Pay Button & Gated Download (Set Price, Pay What You Want, Sales & Discounts)', 'project-hub-suite'),
            [__CLASS__, 'render_paywall_meta_box'],
            PHS_CPT,
            'normal',
            'high'
        );
    }

    public static function get_project_meta(int $post_id): array {
        return [
            'badge_text'     => (string) get_post_meta($post_id, '_phs_badge_text', true),
            'subtitle'       => (string) get_post_meta($post_id, '_phs_subtitle', true),
            'manifest_url'   => (string) get_post_meta($post_id, '_phs_manifest_url', true),
            'github_url'     => (string) get_post_meta($post_id, '_phs_github_url', true),
            'docs_url'       => (string) get_post_meta($post_id, '_phs_docs_url', true),
            'companion_name' => (string) get_post_meta($post_id, '_phs_companion_name', true),
            'companion_url'  => (string) get_post_meta($post_id, '_phs_companion_url', true),
            'donation_goal'  => (float) get_post_meta($post_id, '_phs_donation_goal', true),
            'about_1_title'  => (string) get_post_meta($post_id, '_phs_about_1_title', true),
            'about_1_body'   => (string) get_post_meta($post_id, '_phs_about_1_body', true),
            'about_2_title'  => (string) get_post_meta($post_id, '_phs_about_2_title', true),
            'about_2_body'   => (string) get_post_meta($post_id, '_phs_about_2_body', true),
            'capabilities'   => (string) get_post_meta($post_id, '_phs_capabilities', true),
            'screenshots'    => (string) get_post_meta($post_id, '_phs_screenshots', true),
            'license_notice' => (string) get_post_meta($post_id, '_phs_license_notice', true),
            'readme_md'      => (string) get_post_meta($post_id, '_phs_readme_md', true),
            'help_md'        => (string) get_post_meta($post_id, '_phs_help_md', true),
        ];
    }

    public static function render_meta_box(WP_Post $post): void {
        wp_nonce_field('phs_save_project_meta', 'phs_project_meta_nonce');
        $m = self::get_project_meta($post->ID);
        ?>
        <style>
          .phs-meta-grid { display:grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap:14px; }
          .phs-meta-field { margin-bottom:12px; }
          .phs-meta-field label { display:block; font-weight:600; margin-bottom:4px; }
          .phs-meta-field input[type="text"],
          .phs-meta-field input[type="url"],
          .phs-meta-field input[type="number"],
          .phs-meta-field textarea { width:100%; }
          .phs-meta-hr { margin:18px 0; border:0; border-top:1px solid #dcdcde; }
        </style>

        <div class="phs-meta-grid">
          <div class="phs-meta-field">
            <label for="phs_badge_text"><?php esc_html_e('Hero Badge Text', 'project-hub-suite'); ?></label>
            <input id="phs_badge_text" name="phs_badge_text" type="text" value="<?php echo esc_attr($m['badge_text']); ?>" placeholder="Free for Private & Commercial Use" />
          </div>

          <div class="phs-meta-field">
            <label for="phs_donation_goal"><?php esc_html_e('Project Donation Goal Amount', 'project-hub-suite'); ?></label>
            <input id="phs_donation_goal" name="phs_donation_goal" type="number" step="0.01" min="0" value="<?php echo esc_attr($m['donation_goal'] > 0 ? (string) $m['donation_goal'] : ''); ?>" placeholder="e.g. 1000.00 (0 = no goal bar)" />
          </div>
        </div>

        <div class="phs-meta-field">
          <label for="phs_subtitle"><?php esc_html_e('Hero Subtitle / Summary', 'project-hub-suite'); ?></label>
          <textarea id="phs_subtitle" name="phs_subtitle" rows="2" placeholder="One-sentence summary displayed below the project title..."><?php echo esc_textarea($m['subtitle']); ?></textarea>
        </div>

        <hr class="phs-meta-hr" />
        <h3><?php esc_html_e('Downloads Manifest & External Links', 'project-hub-suite'); ?></h3>

        <div class="phs-meta-field">
          <label for="phs_manifest_url"><?php esc_html_e('Update Manifest JSON URL (powers the live Downloads & xdelta3 Patches tab)', 'project-hub-suite'); ?></label>
          <input id="phs_manifest_url" name="phs_manifest_url" type="url" value="<?php echo esc_attr($m['manifest_url']); ?>" placeholder="https://updates.mce.llc/the-suite/patches/manifest.json" />
        </div>

        <div class="phs-meta-grid">
          <div class="phs-meta-field">
            <label for="phs_github_url"><?php esc_html_e('GitHub Repository URL (optional)', 'project-hub-suite'); ?></label>
            <input id="phs_github_url" name="phs_github_url" type="url" value="<?php echo esc_attr($m['github_url']); ?>" placeholder="https://github.com/owner/repo" />
          </div>
          <div class="phs-meta-field">
            <label for="phs_docs_url"><?php esc_html_e('Documentation / Help URL (optional)', 'project-hub-suite'); ?></label>
            <input id="phs_docs_url" name="phs_docs_url" type="url" value="<?php echo esc_attr($m['docs_url']); ?>" placeholder="https://..." />
          </div>
          <div class="phs-meta-field">
            <label for="phs_companion_name"><?php esc_html_e('Companion Tool / Addon Name (optional)', 'project-hub-suite'); ?></label>
            <input id="phs_companion_name" name="phs_companion_name" type="text" value="<?php echo esc_attr($m['companion_name']); ?>" placeholder="e.g. Standalone Mod Creator" />
          </div>
          <div class="phs-meta-field">
            <label for="phs_companion_url"><?php esc_html_e('Companion Tool Download / Repo URL', 'project-hub-suite'); ?></label>
            <input id="phs_companion_url" name="phs_companion_url" type="url" value="<?php echo esc_attr($m['companion_url']); ?>" placeholder="https://github.com/..." />
          </div>
        </div>

        <hr class="phs-meta-hr" />
        <h3><?php esc_html_e('Overview Cards, Capabilities & Screenshots', 'project-hub-suite'); ?></h3>

        <div class="phs-meta-grid">
          <div class="phs-meta-field">
            <label for="phs_about_1_title"><?php esc_html_e('About Card 1 — Title', 'project-hub-suite'); ?></label>
            <input id="phs_about_1_title" name="phs_about_1_title" type="text" value="<?php echo esc_attr($m['about_1_title']); ?>" placeholder="Unified Workflow" />
            <label for="phs_about_1_body" style="margin-top:8px;"><?php esc_html_e('About Card 1 — Description', 'project-hub-suite'); ?></label>
            <textarea id="phs_about_1_body" name="phs_about_1_body" rows="3"><?php echo esc_textarea($m['about_1_body']); ?></textarea>
          </div>

          <div class="phs-meta-field">
            <label for="phs_about_2_title"><?php esc_html_e('About Card 2 — Title', 'project-hub-suite'); ?></label>
            <input id="phs_about_2_title" name="phs_about_2_title" type="text" value="<?php echo esc_attr($m['about_2_title']); ?>" placeholder="Hardware & Ecosystem" />
            <label for="phs_about_2_body" style="margin-top:8px;"><?php esc_html_e('About Card 2 — Description', 'project-hub-suite'); ?></label>
            <textarea id="phs_about_2_body" name="phs_about_2_body" rows="3"><?php echo esc_textarea($m['about_2_body']); ?></textarea>
          </div>
        </div>

        <div class="phs-meta-field">
          <label for="phs_capabilities"><?php esc_html_e('Core Capabilities (one per line: Title | Description)', 'project-hub-suite'); ?></label>
          <textarea id="phs_capabilities" name="phs_capabilities" rows="4" placeholder="Real-Time 3D Simulation | Preview every cue and fixture live before show night.&#10;Cross-Platform Auto-Updater | One-click xdelta3 binary patches for Windows, Linux, and macOS."><?php echo esc_textarea($m['capabilities']); ?></textarea>
        </div>

        <div class="phs-meta-field">
          <label for="phs_screenshots"><?php esc_html_e('Screenshots Gallery (one per line: Image URL | Title | Caption)', 'project-hub-suite'); ?></label>
          <textarea id="phs_screenshots" name="phs_screenshots" rows="4" placeholder="https://example.com/wp-content/uploads/shot1.png | Main Workspace | Full dual-screen layout with live 3D preview."><?php echo esc_textarea($m['screenshots']); ?></textarea>
        </div>

        <div class="phs-meta-field">
          <label for="phs_license_notice"><?php esc_html_e('License & Compatibility Notice (optional amber callout box)', 'project-hub-suite'); ?></label>
          <textarea id="phs_license_notice" name="phs_license_notice" rows="2" placeholder="Free for private and commercial use..."><?php echo esc_textarea($m['license_notice']); ?></textarea>
        </div>

        <hr class="phs-meta-hr" />
        <h3><?php esc_html_e('Project README.md & HELP.md (Markdown)', 'project-hub-suite'); ?></h3>
        <div class="phs-meta-grid">
          <div class="phs-meta-field">
            <label for="phs_readme_md"><?php esc_html_e('README.md Content (shown in Overview tab)', 'project-hub-suite'); ?></label>
            <textarea id="phs_readme_md" name="phs_readme_md" rows="5" placeholder="# Project Name&#10;Paste or upload README.md via the Project Wizard..."><?php echo esc_textarea($m['readme_md']); ?></textarea>
          </div>
          <div class="phs-meta-field">
            <label for="phs_help_md"><?php esc_html_e('HELP.md Content (adds a Help & Docs tab; or use Docs URL above)', 'project-hub-suite'); ?></label>
            <textarea id="phs_help_md" name="phs_help_md" rows="5" placeholder="# Help &amp; Troubleshooting&#10;Paste or upload HELP.md via the Project Wizard..."><?php echo esc_textarea($m['help_md']); ?></textarea>
          </div>
        </div>

        <p class="description">
          <?php printf(esc_html__('Embed this project portal anywhere with shortcode: %s', 'project-hub-suite'), '<code>[project_hub id="' . (int) $post->ID . '"]</code>'); ?>
        </p>
        <?php
    }

    public static function render_paywall_meta_box(WP_Post $post): void {
        $cfg           = PHS_Paywall::get_config($post->ID);
        $discounts_url = add_query_arg(['post_type' => PHS_CPT, 'page' => 'phs-discounts'], admin_url('edit.php'));
        $paypal_url    = add_query_arg(['post_type' => PHS_CPT, 'page' => 'phs-paypal-settings'], admin_url('edit.php'));
        ?>
        <div class="phs-meta-field">
          <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
            <input id="phs_pay_enabled" name="phs_pay_enabled" type="checkbox" value="1" <?php checked($cfg['enabled']); ?> />
            <span><?php esc_html_e('Hide download link behind a Pay Button (Paywall)', 'project-hub-suite'); ?></span>
          </label>
          <p class="description"><?php esc_html_e('When enabled, the protected download URL below is never printed in page HTML until a visitor pays via PayPal or redeems a free discount code.', 'project-hub-suite'); ?></p>
        </div>

        <div class="phs-meta-grid">
          <div class="phs-meta-field">
            <label for="phs_pay_download_url"><?php esc_html_e('Protected Download URL (Hidden Until Paid)', 'project-hub-suite'); ?></label>
            <input id="phs_pay_download_url" name="phs_pay_download_url" type="url" value="<?php echo esc_attr($cfg['download_url']); ?>" placeholder="https://example.com/files/my-release.zip" />
          </div>
          <div class="phs-meta-field">
            <label for="phs_pay_download_label"><?php esc_html_e('Unlocked Download Button Label', 'project-hub-suite'); ?></label>
            <input id="phs_pay_download_label" name="phs_pay_download_label" type="text" value="<?php echo esc_attr($cfg['download_label']); ?>" placeholder="Download Release (.zip)" />
          </div>
        </div>

        <div class="phs-meta-grid">
          <div class="phs-meta-field">
            <label for="phs_pay_button_label"><?php esc_html_e('Pay / Unlock Button Label (optional override)', 'project-hub-suite'); ?></label>
            <input id="phs_pay_button_label" name="phs_pay_button_label" type="text" value="<?php echo esc_attr((string) get_post_meta($post->ID, '_phs_pay_button_label', true)); ?>" placeholder="<?php echo esc_attr($cfg['button_label']); ?>" />
          </div>
          <div class="phs-meta-field" style="display:flex; flex-direction:column; justify-content:center; gap:6px;">
            <label style="display:flex; align-items:center; gap:8px; font-weight:500; cursor:pointer;">
              <input name="phs_pay_gate_manifest" type="checkbox" value="1" <?php checked($cfg['gate_manifest']); ?> />
              <span><?php esc_html_e('Also hide Manifest Downloads & Patches behind paywall', 'project-hub-suite'); ?></span>
            </label>
            <label style="display:flex; align-items:center; gap:8px; font-weight:500; cursor:pointer;">
              <input name="phs_allow_discounts" type="checkbox" value="1" <?php checked($cfg['allow_discounts']); ?> />
              <span><?php esc_html_e('Allow Discount Codes on this download', 'project-hub-suite'); ?></span>
            </label>
          </div>
        </div>

        <div class="phs-meta-field">
          <label for="phs_pay_description"><?php esc_html_e('Paywall Pitch / Description (shown above the Pay Button)', 'project-hub-suite'); ?></label>
          <textarea id="phs_pay_description" name="phs_pay_description" rows="2" placeholder="Get instant access to the full installer and future updates..."><?php echo esc_textarea($cfg['description']); ?></textarea>
        </div>

        <hr class="phs-meta-hr" />
        <h3><?php esc_html_e('Pricing Mode', 'project-hub-suite'); ?></h3>

        <div class="phs-meta-grid">
          <div class="phs-meta-field">
            <label for="phs_pay_mode"><?php esc_html_e('Pricing Type', 'project-hub-suite'); ?></label>
            <select id="phs_pay_mode" name="phs_pay_mode" style="width:100%;">
              <option value="fixed" <?php selected($cfg['mode'], 'fixed'); ?>><?php esc_html_e('Set Price (Fixed)', 'project-hub-suite'); ?></option>
              <option value="pwyw" <?php selected($cfg['mode'], 'pwyw'); ?>><?php esc_html_e('Pay What You Want', 'project-hub-suite'); ?></option>
            </select>
          </div>

          <div class="phs-meta-field">
            <label for="phs_pay_price"><?php printf(esc_html__('Regular / Suggested Price (%s)', 'project-hub-suite'), esc_html($cfg['currency'])); ?></label>
            <input id="phs_pay_price" name="phs_pay_price" type="number" step="0.01" min="0" value="<?php echo esc_attr($cfg['regular_price'] > 0 ? number_format($cfg['regular_price'], 2, '.', '') : '0.00'); ?>" />
          </div>

          <div class="phs-meta-field">
            <label for="phs_pay_min_price"><?php printf(esc_html__('Minimum Price for Pay What You Want (%s)', 'project-hub-suite'), esc_html($cfg['currency'])); ?></label>
            <input id="phs_pay_min_price" name="phs_pay_min_price" type="number" step="0.01" min="0" value="<?php echo esc_attr(number_format($cfg['min_price'], 2, '.', '')); ?>" />
            <p class="description"><?php esc_html_e('Set to 0.00 to let visitors optionally download for free, or set a minimum floor (e.g. 5.00).', 'project-hub-suite'); ?></p>
          </div>
        </div>

        <hr class="phs-meta-hr" />
        <h3><?php esc_html_e('Sale Pricing (Optional)', 'project-hub-suite'); ?></h3>

        <div class="phs-meta-field">
          <label style="display:flex; align-items:center; gap:8px; cursor:pointer;">
            <input id="phs_sale_enabled" name="phs_sale_enabled" type="checkbox" value="1" <?php checked($cfg['sale_enabled']); ?> />
            <span><?php esc_html_e('Enable Sale Price', 'project-hub-suite'); ?></span>
            <?php if ($cfg['sale_active']): ?>
              <span style="background:#dcfce7; color:#166534; padding:2px 8px; border-radius:999px; font-size:11px; font-weight:600;"><?php esc_html_e('SALE ACTIVE NOW', 'project-hub-suite'); ?></span>
            <?php endif; ?>
          </label>
        </div>

        <div class="phs-meta-grid">
          <div class="phs-meta-field">
            <label for="phs_sale_price"><?php printf(esc_html__('Sale Price (%s)', 'project-hub-suite'), esc_html($cfg['currency'])); ?></label>
            <input id="phs_sale_price" name="phs_sale_price" type="number" step="0.01" min="0" value="<?php echo esc_attr(get_post_meta($post->ID, '_phs_sale_price', true) !== '' ? number_format($cfg['sale_price'], 2, '.', '') : ''); ?>" placeholder="e.g. 9.99 (0.00 = free sale)" />
          </div>
          <div class="phs-meta-field">
            <label for="phs_sale_label"><?php esc_html_e('Sale Badge Text', 'project-hub-suite'); ?></label>
            <input id="phs_sale_label" name="phs_sale_label" type="text" value="<?php echo esc_attr((string) get_post_meta($post->ID, '_phs_sale_label', true)); ?>" placeholder="e.g. 50% OFF Launch Sale" />
          </div>
          <div class="phs-meta-field">
            <label for="phs_sale_start"><?php esc_html_e('Sale Starts (optional)', 'project-hub-suite'); ?></label>
            <input id="phs_sale_start" name="phs_sale_start" type="datetime-local" value="<?php echo esc_attr($cfg['sale_start']); ?>" style="width:100%;" />
          </div>
          <div class="phs-meta-field">
            <label for="phs_sale_end"><?php esc_html_e('Sale Ends (optional)', 'project-hub-suite'); ?></label>
            <input id="phs_sale_end" name="phs_sale_end" type="datetime-local" value="<?php echo esc_attr($cfg['sale_end']); ?>" style="width:100%;" />
          </div>
        </div>

        <hr class="phs-meta-hr" />
        <h3><?php esc_html_e('Download Access Duration (Per-Project)', 'project-hub-suite'); ?></h3>
        <div class="phs-meta-grid">
          <div class="phs-meta-field">
            <label for="phs_unlock_duration_mode"><?php esc_html_e('Access Duration Mode', 'project-hub-suite'); ?></label>
            <select id="phs_unlock_duration_mode" name="phs_unlock_duration_mode" style="width:100%;">
              <option value="global" <?php selected($cfg['unlock_duration_mode'], 'global'); ?>><?php esc_html_e('Use Global Default (PayPal & Pay Button Settings)', 'project-hub-suite'); ?></option>
              <option value="forever" <?php selected($cfg['unlock_duration_mode'], 'forever'); ?>><?php esc_html_e('Lifetime / Own Forever (Never Expires)', 'project-hub-suite'); ?></option>
              <option value="relative" <?php selected($cfg['unlock_duration_mode'], 'relative'); ?>><?php esc_html_e('Custom Duration After Unlock (Hours / Days / Weeks / Months / Years)', 'project-hub-suite'); ?></option>
              <option value="fixed_date" <?php selected($cfg['unlock_duration_mode'], 'fixed_date'); ?>><?php esc_html_e('Fixed Expiration Date (Limited-Time Project)', 'project-hub-suite'); ?></option>
            </select>
          </div>
          <div class="phs-meta-field">
            <label for="phs_unlock_duration_value"><?php esc_html_e('Custom Duration Length & Unit', 'project-hub-suite'); ?></label>
            <div style="display:flex; gap:8px;">
              <input id="phs_unlock_duration_value" name="phs_unlock_duration_value" type="number" step="1" min="1" value="<?php echo (int) $cfg['unlock_duration_value']; ?>" style="width:100px;" />
              <select id="phs_unlock_duration_unit" name="phs_unlock_duration_unit" style="flex:1;">
                <option value="hours" <?php selected($cfg['unlock_duration_unit'], 'hours'); ?>><?php esc_html_e('Hours', 'project-hub-suite'); ?></option>
                <option value="days" <?php selected($cfg['unlock_duration_unit'], 'days'); ?>><?php esc_html_e('Days', 'project-hub-suite'); ?></option>
                <option value="weeks" <?php selected($cfg['unlock_duration_unit'], 'weeks'); ?>><?php esc_html_e('Weeks', 'project-hub-suite'); ?></option>
                <option value="months" <?php selected($cfg['unlock_duration_unit'], 'months'); ?>><?php esc_html_e('Months', 'project-hub-suite'); ?></option>
                <option value="years" <?php selected($cfg['unlock_duration_unit'], 'years'); ?>><?php esc_html_e('Years', 'project-hub-suite'); ?></option>
              </select>
            </div>
          </div>
          <div class="phs-meta-field">
            <label for="phs_unlock_expires_at"><?php esc_html_e('Fixed Expiration Date/Time (Limited-Time Project)', 'project-hub-suite'); ?></label>
            <input id="phs_unlock_expires_at" name="phs_unlock_expires_at" type="datetime-local" value="<?php echo esc_attr($cfg['unlock_expires_at']); ?>" style="width:100%;" />
          </div>
        </div>

        <p class="description">
          <?php
          printf(
              esc_html__('Standalone Pay Button shortcode: %1$s | Manage %2$s or %3$s.', 'project-hub-suite'),
              '<code>[project_hub_paywall id="' . (int) $post->ID . '"]</code>',
              '<a href="' . esc_url($discounts_url) . '">' . esc_html__('Discount Codes', 'project-hub-suite') . '</a>',
              '<a href="' . esc_url($paypal_url) . '">' . esc_html__('PayPal & Pay Button Settings', 'project-hub-suite') . '</a>'
          );
          ?>
        </p>
        <?php
    }

    public static function save_meta_boxes(int $post_id, WP_Post $post): void {
        if (!isset($_POST['phs_project_meta_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['phs_project_meta_nonce'])), 'phs_save_project_meta')) {
            return;
        }
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        self::save_project_meta_from_array($post_id, $_POST);
    }

    /**
     * Sanitize and persist all Project Hub Portal & Paywall meta fields from an unslashed/POST array.
     */
    public static function save_project_meta_from_array(int $post_id, array $src): void {
        $text_fields = [
            'phs_badge_text'     => '_phs_badge_text',
            'phs_companion_name' => '_phs_companion_name',
            'phs_about_1_title'  => '_phs_about_1_title',
            'phs_about_2_title'  => '_phs_about_2_title',
        ];
        foreach ($text_fields as $field => $meta_key) {
            update_post_meta($post_id, $meta_key, sanitize_text_field(wp_unslash((string) ($src[$field] ?? ''))));
        }

        $url_fields = [
            'phs_manifest_url'  => '_phs_manifest_url',
            'phs_github_url'    => '_phs_github_url',
            'phs_docs_url'      => '_phs_docs_url',
            'phs_companion_url' => '_phs_companion_url',
        ];
        foreach ($url_fields as $field => $meta_key) {
            update_post_meta($post_id, $meta_key, esc_url_raw(wp_unslash((string) ($src[$field] ?? ''))));
        }

        $textarea_fields = [
            'phs_subtitle'       => '_phs_subtitle',
            'phs_about_1_body'   => '_phs_about_1_body',
            'phs_about_2_body'   => '_phs_about_2_body',
            'phs_capabilities'   => '_phs_capabilities',
            'phs_screenshots'    => '_phs_screenshots',
            'phs_license_notice' => '_phs_license_notice',
        ];
        foreach ($textarea_fields as $field => $meta_key) {
            update_post_meta($post_id, $meta_key, sanitize_textarea_field(wp_unslash((string) ($src[$field] ?? ''))));
        }

        // Preserve Markdown code blocks/angle brackets (escaped on output via esc_html + wp_kses_post), capped at 512 KB
        $md_fields = [
            'phs_readme_md' => '_phs_readme_md',
            'phs_help_md'   => '_phs_help_md',
        ];
        foreach ($md_fields as $field => $meta_key) {
            $raw_md = str_replace("\0", '', wp_check_invalid_utf8(wp_unslash((string) ($src[$field] ?? ''))));
            if (strlen($raw_md) > 524288) {
                $raw_md = substr($raw_md, 0, 524288);
            }
            update_post_meta($post_id, $meta_key, trim($raw_md));
        }

        $goal = max(0.0, round((float) ($src['phs_donation_goal'] ?? 0), 2));
        update_post_meta($post_id, '_phs_donation_goal', $goal);

        // Paywall / Pay Button settings
        update_post_meta($post_id, '_phs_pay_enabled', !empty($src['phs_pay_enabled']) ? 1 : 0);
        update_post_meta($post_id, '_phs_pay_download_url', esc_url_raw(wp_unslash((string) ($src['phs_pay_download_url'] ?? ''))));
        update_post_meta($post_id, '_phs_pay_download_label', sanitize_text_field(wp_unslash((string) ($src['phs_pay_download_label'] ?? ''))));
        update_post_meta($post_id, '_phs_pay_button_label', sanitize_text_field(wp_unslash((string) ($src['phs_pay_button_label'] ?? ''))));
        update_post_meta($post_id, '_phs_pay_description', sanitize_textarea_field(wp_unslash((string) ($src['phs_pay_description'] ?? ''))));
        update_post_meta($post_id, '_phs_pay_gate_manifest', !empty($src['phs_pay_gate_manifest']) ? 1 : 0);
        update_post_meta($post_id, '_phs_allow_discounts', !empty($src['phs_allow_discounts']) ? 1 : 0);

        $pay_mode = sanitize_text_field(wp_unslash((string) ($src['phs_pay_mode'] ?? 'fixed')));
        update_post_meta($post_id, '_phs_pay_mode', in_array($pay_mode, ['fixed', 'pwyw'], true) ? $pay_mode : 'fixed');

        update_post_meta($post_id, '_phs_pay_price', max(0.0, round((float) ($src['phs_pay_price'] ?? 0), 2)));
        update_post_meta($post_id, '_phs_pay_min_price', max(0.0, round((float) ($src['phs_pay_min_price'] ?? 0), 2)));

        // Sale settings
        update_post_meta($post_id, '_phs_sale_enabled', !empty($src['phs_sale_enabled']) ? 1 : 0);
        $raw_sale_price = trim((string) wp_unslash((string) ($src['phs_sale_price'] ?? '')));
        if ($raw_sale_price === '') {
            delete_post_meta($post_id, '_phs_sale_price');
        } else {
            update_post_meta($post_id, '_phs_sale_price', max(0.0, round((float) $raw_sale_price, 2)));
        }
        update_post_meta($post_id, '_phs_sale_label', sanitize_text_field(wp_unslash((string) ($src['phs_sale_label'] ?? ''))));
        update_post_meta($post_id, '_phs_sale_start', sanitize_text_field(wp_unslash((string) ($src['phs_sale_start'] ?? ''))));
        update_post_meta($post_id, '_phs_sale_end', sanitize_text_field(wp_unslash((string) ($src['phs_sale_end'] ?? ''))));

        // Per-project download access duration
        $dur_mode = sanitize_text_field(wp_unslash((string) ($src['phs_unlock_duration_mode'] ?? 'global')));
        if (!in_array($dur_mode, ['global', 'forever', 'relative', 'fixed_date'], true)) {
            $dur_mode = 'global';
        }
        update_post_meta($post_id, '_phs_unlock_duration_mode', $dur_mode);

        $dur_unit = sanitize_text_field(wp_unslash((string) ($src['phs_unlock_duration_unit'] ?? 'hours')));
        if (!in_array($dur_unit, ['hours', 'days', 'weeks', 'months', 'years'], true)) {
            $dur_unit = 'hours';
        }
        $dur_max_map = [
            'hours'  => 876000,
            'days'   => 36500,
            'weeks'  => 5200,
            'months' => 1200,
            'years'  => 100,
        ];
        $dur_val = min($dur_max_map[$dur_unit], max(1, (int) ($src['phs_unlock_duration_value'] ?? 72)));
        update_post_meta($post_id, '_phs_unlock_duration_value', $dur_val);
        update_post_meta($post_id, '_phs_unlock_duration_unit', $dur_unit);
        update_post_meta($post_id, '_phs_unlock_expires_at', sanitize_text_field(wp_unslash((string) ($src['phs_unlock_expires_at'] ?? ''))));
    }
}
