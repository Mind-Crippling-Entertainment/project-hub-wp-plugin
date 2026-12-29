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

        <p class="description">
          <?php printf(esc_html__('Embed this project portal anywhere with shortcode: %s', 'project-hub-suite'), '<code>[project_hub id="' . (int) $post->ID . '"]</code>'); ?>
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

        $text_fields = [
            'phs_badge_text'     => '_phs_badge_text',
            'phs_companion_name' => '_phs_companion_name',
            'phs_about_1_title'  => '_phs_about_1_title',
            'phs_about_2_title'  => '_phs_about_2_title',
        ];
        foreach ($text_fields as $field => $meta_key) {
            update_post_meta($post_id, $meta_key, sanitize_text_field(wp_unslash($_POST[$field] ?? '')));
        }

        $url_fields = [
            'phs_manifest_url'  => '_phs_manifest_url',
            'phs_github_url'    => '_phs_github_url',
            'phs_docs_url'      => '_phs_docs_url',
            'phs_companion_url' => '_phs_companion_url',
        ];
        foreach ($url_fields as $field => $meta_key) {
            update_post_meta($post_id, $meta_key, esc_url_raw(wp_unslash($_POST[$field] ?? '')));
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
            update_post_meta($post_id, $meta_key, sanitize_textarea_field(wp_unslash($_POST[$field] ?? '')));
        }

        $goal = max(0.0, round((float) ($_POST['phs_donation_goal'] ?? 0), 2));
        update_post_meta($post_id, '_phs_donation_goal', $goal);
    }
}
