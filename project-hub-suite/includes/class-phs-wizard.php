<?php
/**
 * Guided Project Page Wizard (WP Admin "Add New Project" AND "Edit Project" screens).
 *
 * Opens by default when creating or editing a `phs_project`, pre-filling all fields
 * when editing, and works alongside both the Block Editor (Gutenberg) and Classic Editor.
 *
 * @package PHS
 */

if (!defined('ABSPATH')) {
    exit;
}

class PHS_Wizard {

    public static function init(): void {
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_assets']);
        add_action('admin_footer', [__CLASS__, 'render_wizard_modal'], 5);
        add_action('admin_post_phs_wizard_create', [__CLASS__, 'handle_wizard_create']);
        add_action('admin_notices', [__CLASS__, 'render_created_notice']);
    }

    /**
     * True on WP Admin "Add New Project" (`post-new.php`) and "Edit Project" (`post.php`) for `phs_project`.
     */
    private static function is_project_editor_screen(): bool {
        if (!function_exists('get_current_screen')) {
            return false;
        }
        $screen = get_current_screen();
        return $screen instanceof WP_Screen
            && $screen->base === 'post'
            && $screen->post_type === PHS_CPT;
    }

    private static function parse_lines(string $raw, int $cols): array {
        $rows  = [];
        $lines = preg_split('/\r\n|\r|\n/', trim($raw)) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $line, $cols));
            while (count($parts) < $cols) {
                $parts[] = '';
            }
            $rows[] = $parts;
        }
        return $rows;
    }

    public static function render_created_notice(): void {
        if (empty($_GET['phs_wizard_created'])) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->post_type !== PHS_CPT) {
            return;
        }
        $status  = sanitize_text_field(wp_unslash((string) $_GET['phs_wizard_created']));
        $post_id = isset($_GET['post']) ? (int) $_GET['post'] : 0;
        $view    = ($post_id > 0 && get_post_type($post_id) === PHS_CPT && current_user_can('edit_post', $post_id))
            ? get_permalink($post_id)
            : '';
        ?>
        <div class="notice notice-success is-dismissible">
          <p>
            <strong>
              <?php
              if ($status === 'publish') {
                  esc_html_e('Project Page saved & published via Setup Wizard!', 'project-hub-suite');
              } elseif ($status === 'private') {
                  esc_html_e('Private Project Page updated via Setup Wizard!', 'project-hub-suite');
              } else {
                  esc_html_e('Project Page draft saved via Setup Wizard!', 'project-hub-suite');
              }
              ?>
            </strong>
            <?php if ($view): ?>
              <a href="<?php echo esc_url($view); ?>" target="_blank" style="margin-left:8px;"><?php esc_html_e('View Project Portal →', 'project-hub-suite'); ?></a>
            <?php endif; ?>
          </p>
        </div>
        <?php
    }

    public static function enqueue_assets(string $hook): void {
        if (($hook !== 'post-new.php' && $hook !== 'post.php') || !self::is_project_editor_screen()) {
            return;
        }

        wp_enqueue_media();
        wp_enqueue_style(
            'phs-wizard',
            PHS_PLUGIN_URL . 'assets/css/phs-wizard.css',
            [],
            PHS_VERSION
        );
        wp_enqueue_script(
            'phs-wizard',
            PHS_PLUGIN_URL . 'assets/js/phs-wizard.js',
            ['jquery'],
            PHS_VERSION,
            true
        );

        global $post;
        $pid     = ($post instanceof WP_Post && $post->post_type === PHS_CPT) ? (int) $post->ID : 0;
        $is_edit = $pid > 0 && $post->post_status !== 'auto-draft';
        $meta    = $is_edit ? PHS_CPT::get_project_meta($pid) : [];

        $caps  = $is_edit ? self::parse_lines((string) ($meta['capabilities'] ?? ''), 2) : [];
        $shots = $is_edit ? self::parse_lines((string) ($meta['screenshots'] ?? ''), 3) : [];
        $opts  = phs_get_settings();

        // Open by default on New Project & Edit Project, except right after saving from the wizard
        $auto_open = empty($_GET['phs_wizard_created']);

        wp_localize_script('phs-wizard', 'PhsWizardConfig', [
            'currency'            => strtoupper(trim((string) ($opts['currency'] ?? 'USD'))),
            'defaultPayLabel'     => (string) ($opts['pay_button_label'] ?? 'Pay & Unlock Download'),
            'canPublish'          => current_user_can('publish_posts'),
            'isEdit'              => $is_edit,
            'autoOpen'            => $auto_open,
            'initialCapabilities' => $caps,
            'initialScreenshots'  => $shots,
        ]);
    }

    public static function render_wizard_modal(): void {
        if (!self::is_project_editor_screen()) {
            return;
        }

        global $post;
        $pid           = ($post instanceof WP_Post && $post->post_type === PHS_CPT) ? (int) $post->ID : 0;
        $is_edit       = $pid > 0 && $post->post_status !== 'auto-draft';
        $auto_draft_id = ($pid > 0 && $post->post_status === 'auto-draft') ? $pid : 0;
        $edit_post_id  = $is_edit ? $pid : 0;

        $m = $is_edit ? PHS_CPT::get_project_meta($pid) : [
            'badge_text'     => '',
            'subtitle'       => '',
            'manifest_url'   => '',
            'github_url'     => '',
            'docs_url'       => '',
            'companion_name' => '',
            'companion_url'  => '',
            'donation_goal'  => 0.0,
            'about_1_title'  => '',
            'about_1_body'   => '',
            'about_2_title'  => '',
            'about_2_body'   => '',
            'capabilities'   => '',
            'screenshots'    => '',
            'license_notice' => '',
            'readme_md'      => '',
            'help_md'        => '',
        ];

        $pw = $is_edit ? PHS_Paywall::get_config($pid) : [
            'enabled'         => false,
            'mode'            => 'fixed',
            'regular_price'   => 10.00,
            'min_price'       => 0.00,
            'sale_enabled'    => false,
            'sale_price'      => 0.00,
            'sale_start'      => '',
            'sale_end'        => '',
            'sale_label'      => '',
            'button_label'    => '',
            'description'     => '',
            'download_url'    => '',
            'download_label'  => '',
            'gate_manifest'         => true,
            'allow_discounts'       => true,
            'unlock_duration_mode'  => 'global',
            'unlock_duration_value' => 72,
            'unlock_duration_unit'  => 'hours',
            'unlock_expires_at'     => '',
        ];

        $raw_btn_label  = $is_edit ? (string) get_post_meta($pid, '_phs_pay_button_label', true) : '';
        $raw_dl_label   = $is_edit ? (string) get_post_meta($pid, '_phs_pay_download_label', true) : '';
        $raw_sale_price = $is_edit ? (string) get_post_meta($pid, '_phs_sale_price', true) : '';
        $raw_sale_label = $is_edit ? (string) get_post_meta($pid, '_phs_sale_label', true) : '';

        $post_title   = $is_edit ? (string) $post->post_title : '';
        $post_content = $is_edit ? (string) $post->post_content : '';
        $is_private   = $is_edit && $post->post_status === 'private';

        $opts          = phs_get_settings();
        $currency      = strtoupper(trim((string) ($opts['currency'] ?? 'USD')));
        $default_label = (string) ($opts['pay_button_label'] ?? 'Pay & Unlock Download');
        $can_publish   = current_user_can('publish_posts');
        $discounts_url = add_query_arg(['post_type' => PHS_CPT, 'page' => 'phs-discounts'], admin_url('edit.php'));
        $auto_open     = empty($_GET['phs_wizard_created']);
        ?>
        <!-- Floating Re-open Pill -->
        <button type="button" id="phsWizardReopenBtn" class="phs-wiz-reopen" style="<?php echo $auto_open ? 'display:none;' : 'display:inline-flex;'; ?>">
          &#10024; <?php echo $is_edit ? esc_html__('Open Project Edit Wizard', 'project-hub-suite') : esc_html__('Open Project Setup Wizard', 'project-hub-suite'); ?>
        </button>

        <!-- Full-Screen Guided Wizard Modal -->
        <div id="phsWizardOverlay" class="phs-wiz-overlay" role="dialog" aria-modal="true" aria-labelledby="phsWizardTitle" style="<?php echo $auto_open ? '' : 'display:none;'; ?>">
          <div class="phs-wiz-dialog">

            <header class="phs-wiz-header">
              <div>
                <div class="phs-wiz-kicker"><?php esc_html_e('Project Hub Suite', 'project-hub-suite'); ?></div>
                <h1 id="phsWizardTitle">
                  <?php echo $is_edit ? esc_html__('Edit Project Page Wizard', 'project-hub-suite') : esc_html__('New Project Page Wizard', 'project-hub-suite'); ?>
                </h1>
              </div>
              <button type="button" id="phsWizardSkipBtn" class="phs-wiz-close">
                <?php esc_html_e('Use Standard Editor', 'project-hub-suite'); ?> &times;
              </button>
            </header>

            <!-- Step Progress Bar -->
            <nav class="phs-wiz-stepper" aria-label="<?php esc_attr_e('Wizard steps', 'project-hub-suite'); ?>">
              <button type="button" class="phs-wiz-step is-active" data-wiz-jump="1">
                <span class="phs-wiz-step-num">1</span>
                <span class="phs-wiz-step-lbl"><?php esc_html_e('Identity & Hero', 'project-hub-suite'); ?></span>
              </button>
              <button type="button" class="phs-wiz-step" data-wiz-jump="2">
                <span class="phs-wiz-step-num">2</span>
                <span class="phs-wiz-step-lbl"><?php esc_html_e('Downloads & Docs', 'project-hub-suite'); ?></span>
              </button>
              <button type="button" class="phs-wiz-step" data-wiz-jump="3">
                <span class="phs-wiz-step-num">3</span>
                <span class="phs-wiz-step-lbl"><?php esc_html_e('Pay Button & Sales', 'project-hub-suite'); ?></span>
              </button>
              <button type="button" class="phs-wiz-step" data-wiz-jump="4">
                <span class="phs-wiz-step-num">4</span>
                <span class="phs-wiz-step-lbl"><?php esc_html_e('Showcase & Media', 'project-hub-suite'); ?></span>
              </button>
              <button type="button" class="phs-wiz-step" data-wiz-jump="5">
                <span class="phs-wiz-step-num">5</span>
                <span class="phs-wiz-step-lbl"><?php esc_html_e('Review & Save', 'project-hub-suite'); ?></span>
              </button>
            </nav>

            <form id="phsWizardForm" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
              <?php wp_nonce_field('phs_wizard_create'); ?>
              <input type="hidden" name="action" value="phs_wizard_create" />
              <input type="hidden" name="phs_auto_draft_id" value="<?php echo (int) $auto_draft_id; ?>" />
              <input type="hidden" name="phs_edit_post_id" value="<?php echo (int) $edit_post_id; ?>" />
              <input type="hidden" id="phsWizPublishMode" name="phs_publish_mode" value="<?php echo $can_publish ? 'publish' : 'draft'; ?>" />
              <input type="hidden" id="phsWizCapabilitiesHidden" name="phs_capabilities" value="" />
              <input type="hidden" id="phsWizScreenshotsHidden" name="phs_screenshots" value="" />

              <div class="phs-wiz-body">
                <div id="phsWizErrorBanner" class="phs-wiz-alert" style="display:none;"></div>

                <!-- STEP 1: IDENTITY & HERO -->
                <section class="phs-wiz-pane is-active" data-wiz-step="1">
                  <div class="phs-wiz-tip">
                    <strong><?php esc_html_e('Tip:', 'project-hub-suite'); ?></strong>
                    <?php esc_html_e('Give your project a clear name, a short status badge, and a punchy one-sentence pitch for the hero banner.', 'project-hub-suite'); ?>
                  </div>

                  <div class="phs-wiz-field">
                    <label for="phsWizTitle"><?php esc_html_e('Project Title', 'project-hub-suite'); ?> <span class="phs-req">*</span></label>
                    <input id="phsWizTitle" name="phs_post_title" type="text" required value="<?php echo esc_attr($post_title); ?>" placeholder="e.g. The Suite — Live Show Controller" />
                  </div>

                  <div class="phs-wiz-field">
                    <label for="phsWizBadge"><?php esc_html_e('Hero Badge Text', 'project-hub-suite'); ?></label>
                    <input id="phsWizBadge" name="phs_badge_text" type="text" value="<?php echo esc_attr($m['badge_text']); ?>" placeholder="e.g. Free for Private & Commercial Use" />
                    <div class="phs-wiz-chips">
                      <button type="button" class="phs-wiz-chip" data-chip-target="phsWizBadge" data-chip-val="Free for Private &amp; Commercial Use">Free for Private &amp; Commercial Use</button>
                      <button type="button" class="phs-wiz-chip" data-chip-target="phsWizBadge" data-chip-val="Open Source">Open Source</button>
                      <button type="button" class="phs-wiz-chip" data-chip-target="phsWizBadge" data-chip-val="Early Access">Early Access</button>
                      <button type="button" class="phs-wiz-chip" data-chip-target="phsWizBadge" data-chip-val="Pro Release Available">Pro Release Available</button>
                    </div>
                  </div>

                  <div class="phs-wiz-field">
                    <label for="phsWizSubtitle"><?php esc_html_e('Hero Subtitle / One-Line Pitch', 'project-hub-suite'); ?></label>
                    <textarea id="phsWizSubtitle" name="phs_subtitle" rows="2" placeholder="One concise sentence explaining what your project does and who it is for..."><?php echo esc_textarea($m['subtitle']); ?></textarea>
                  </div>

                  <div class="phs-wiz-grid-2">
                    <div class="phs-wiz-field">
                      <label for="phsWizGoal"><?php printf(esc_html__('Funding / Donation Goal (%s, optional)', 'project-hub-suite'), esc_html($currency)); ?></label>
                      <input id="phsWizGoal" name="phs_donation_goal" type="number" step="0.01" min="0" value="<?php echo $m['donation_goal'] > 0 ? esc_attr(number_format((float) $m['donation_goal'], 2, '.', '')) : ''; ?>" placeholder="e.g. 1000.00 (leave blank for no goal bar)" />
                    </div>
                    <div class="phs-wiz-field">
                      <label for="phsWizLicense"><?php esc_html_e('License / Compatibility Callout (optional)', 'project-hub-suite'); ?></label>
                      <input id="phsWizLicense" name="phs_license_notice" type="text" value="<?php echo esc_attr($m['license_notice']); ?>" placeholder="e.g. Windows 10/11, Linux &amp; macOS — AGPLv3" />
                    </div>
                  </div>

                  <div class="phs-wiz-field">
                    <label for="phsWizContent"><?php esc_html_e('Overview Body Text (optional)', 'project-hub-suite'); ?></label>
                    <textarea id="phsWizContent" name="phs_post_content" rows="4" placeholder="Write a longer overview or intro (you can also upload README.md in Step 2)..."><?php echo esc_textarea($post_content); ?></textarea>
                  </div>
                </section>

                <!-- STEP 2: DOWNLOADS, UPDATES, README.MD & HELP.MD / HELP URL -->
                <section class="phs-wiz-pane" data-wiz-step="2">
                  <div class="phs-wiz-tip">
                    <strong><?php esc_html_e('Tip:', 'project-hub-suite'); ?></strong>
                    <?php esc_html_e('Configure your download source(s) here (Update Manifest JSON and/or Direct Download File). In Step 3, you can optionally hide these exact downloads behind a Pay Button. You can also upload README.md and HELP.md (or link an external Help URL).', 'project-hub-suite'); ?>
                  </div>

                  <div class="phs-wiz-subcard">
                    <h3><?php esc_html_e('Downloads & Updates Structure', 'project-hub-suite'); ?></h3>
                    <div class="phs-wiz-field">
                      <label for="phsWizManifest"><?php esc_html_e('Update Manifest JSON URL (multi-platform installers & xdelta3 patches)', 'project-hub-suite'); ?></label>
                      <input id="phsWizManifest" name="phs_manifest_url" type="url" value="<?php echo esc_attr($m['manifest_url']); ?>" placeholder="https://updates.example.com/my-project/patches/manifest.json" />
                    </div>

                    <div class="phs-wiz-grid-2">
                      <div class="phs-wiz-field" style="margin-bottom:0;">
                        <label for="phsWizPayUrl"><?php esc_html_e('Direct Download File URL (optional)', 'project-hub-suite'); ?></label>
                        <input id="phsWizPayUrl" name="phs_pay_download_url" type="url" value="<?php echo esc_attr($pw['download_url']); ?>" placeholder="https://example.com/files/my-release.zip" />
                      </div>
                      <div class="phs-wiz-field" style="margin-bottom:0;">
                        <label for="phsWizPayDlLabel"><?php esc_html_e('Direct Download Button Label', 'project-hub-suite'); ?></label>
                        <input id="phsWizPayDlLabel" name="phs_pay_download_label" type="text" value="<?php echo esc_attr($raw_dl_label); ?>" placeholder="Download Release (.zip)" />
                      </div>
                    </div>
                  </div>

                  <div class="phs-wiz-subcard" style="margin-top:14px;">
                    <h3><?php esc_html_e('README.md & Help Documentation', 'project-hub-suite'); ?></h3>
                    <div class="phs-wiz-grid-2">
                      <div class="phs-wiz-field">
                        <label for="phsWizReadmeMd"><?php esc_html_e('Project README.md (rendered in Overview tab)', 'project-hub-suite'); ?></label>
                        <div class="phs-wiz-md-bar">
                          <label class="button button-secondary phs-wiz-file-btn">
                            &#128196; <?php esc_html_e('Upload README.md', 'project-hub-suite'); ?>
                            <input id="phsWizReadmeFile" type="file" accept=".md,.markdown,.txt" style="display:none;" />
                          </label>
                          <span id="phsWizReadmeStatus" class="phs-wiz-file-status">
                            <?php echo $m['readme_md'] !== '' ? esc_html__('Loaded', 'project-hub-suite') : esc_html__('No file uploaded', 'project-hub-suite'); ?>
                          </span>
                          <button type="button" id="phsWizReadmeClear" class="button-link phs-wiz-clear-link" style="<?php echo $m['readme_md'] !== '' ? '' : 'display:none;'; ?>"><?php esc_html_e('Clear', 'project-hub-suite'); ?></button>
                        </div>
                        <textarea id="phsWizReadmeMd" name="phs_readme_md" rows="4" placeholder="# Project Name&#10;Upload a README.md file above or paste Markdown here..."><?php echo esc_textarea($m['readme_md']); ?></textarea>
                      </div>

                      <div class="phs-wiz-field">
                        <label for="phsWizHelpMd"><?php esc_html_e('Project HELP.md (creates a Help & Docs tab)', 'project-hub-suite'); ?></label>
                        <div class="phs-wiz-md-bar">
                          <label class="button button-secondary phs-wiz-file-btn">
                            &#128214; <?php esc_html_e('Upload HELP.md', 'project-hub-suite'); ?>
                            <input id="phsWizHelpFile" type="file" accept=".md,.markdown,.txt" style="display:none;" />
                          </label>
                          <span id="phsWizHelpStatus" class="phs-wiz-file-status">
                            <?php echo $m['help_md'] !== '' ? esc_html__('Loaded', 'project-hub-suite') : esc_html__('No file uploaded', 'project-hub-suite'); ?>
                          </span>
                          <button type="button" id="phsWizHelpClear" class="button-link phs-wiz-clear-link" style="<?php echo $m['help_md'] !== '' ? '' : 'display:none;'; ?>"><?php esc_html_e('Clear', 'project-hub-suite'); ?></button>
                        </div>
                        <textarea id="phsWizHelpMd" name="phs_help_md" rows="4" placeholder="# Help &amp; Troubleshooting&#10;Upload a HELP.md file above or paste Markdown here..."><?php echo esc_textarea($m['help_md']); ?></textarea>
                      </div>
                    </div>

                    <div class="phs-wiz-grid-2">
                      <div class="phs-wiz-field" style="margin-bottom:0;">
                        <label for="phsWizDocs"><?php esc_html_e('External Help / Documentation URL (optional)', 'project-hub-suite'); ?></label>
                        <input id="phsWizDocs" name="phs_docs_url" type="url" value="<?php echo esc_attr($m['docs_url']); ?>" placeholder="https://docs.example.com" />
                      </div>
                      <div class="phs-wiz-field" style="margin-bottom:0;">
                        <label for="phsWizGithub"><?php esc_html_e('GitHub Repository URL (optional)', 'project-hub-suite'); ?></label>
                        <input id="phsWizGithub" name="phs_github_url" type="url" value="<?php echo esc_attr($m['github_url']); ?>" placeholder="https://github.com/owner/repo" />
                      </div>
                    </div>
                  </div>

                  <div class="phs-wiz-grid-2" style="margin-top:14px;">
                    <div class="phs-wiz-field">
                      <label for="phsWizCompName"><?php esc_html_e('Companion Tool / Addon Name (optional)', 'project-hub-suite'); ?></label>
                      <input id="phsWizCompName" name="phs_companion_name" type="text" value="<?php echo esc_attr($m['companion_name']); ?>" placeholder="e.g. Standalone Mod Creator" />
                    </div>
                    <div class="phs-wiz-field">
                      <label for="phsWizCompUrl"><?php esc_html_e('Companion Tool URL (optional)', 'project-hub-suite'); ?></label>
                      <input id="phsWizCompUrl" name="phs_companion_url" type="url" value="<?php echo esc_attr($m['companion_url']); ?>" placeholder="https://github.com/..." />
                    </div>
                  </div>
                </section>

                <!-- STEP 3: PAY BUTTON & GATED DOWNLOAD (USES STEP 2 DOWNLOAD STRUCTURE) -->
                <section class="phs-wiz-pane" data-wiz-step="3">
                  <div class="phs-wiz-tip">
                    <strong><?php esc_html_e('Tip:', 'project-hub-suite'); ?></strong>
                    <?php
                    printf(
                        esc_html__('Enable the Pay Button below to hide the download structure you configured in Step 2 behind PayPal checkout (Set Price or Pay What You Want), Sales, and %s.', 'project-hub-suite'),
                        '<a href="' . esc_url($discounts_url) . '" target="_blank">' . esc_html__('Discount Codes', 'project-hub-suite') . '</a>'
                    );
                    ?>
                  </div>

                  <div id="phsWizStep2DownloadsPreview" class="phs-wiz-dl-linkbox"></div>

                  <label class="phs-wiz-toggle-card">
                    <input id="phsWizPayEnabled" name="phs_pay_enabled" type="checkbox" value="1" <?php checked($pw['enabled']); ?> />
                    <div>
                      <strong><?php esc_html_e('Hide downloads behind a Pay Button (Paywall)', 'project-hub-suite'); ?></strong>
                      <span><?php esc_html_e('Your Step 2 download link(s) stay hidden on the server until payment or a 100%-off discount code is verified.', 'project-hub-suite'); ?></span>
                    </div>
                  </label>

                  <div id="phsWizPayFields" class="phs-wiz-pay-fields" style="<?php echo $pw['enabled'] ? '' : 'display:none;'; ?>">
                    <div class="phs-wiz-field">
                      <label><?php esc_html_e('Pricing Mode', 'project-hub-suite'); ?></label>
                      <div class="phs-wiz-radio-cards">
                        <label class="phs-wiz-radio-card <?php echo $pw['mode'] === 'fixed' ? 'is-selected' : ''; ?>">
                          <input type="radio" name="phs_pay_mode" value="fixed" <?php checked($pw['mode'], 'fixed'); ?> />
                          <strong><?php esc_html_e('Set Price (Fixed)', 'project-hub-suite'); ?></strong>
                          <span><?php esc_html_e('Charge a fixed price (supports sales & discount codes).', 'project-hub-suite'); ?></span>
                        </label>
                        <label class="phs-wiz-radio-card <?php echo $pw['mode'] === 'pwyw' ? 'is-selected' : ''; ?>">
                          <input type="radio" name="phs_pay_mode" value="pwyw" <?php checked($pw['mode'], 'pwyw'); ?> />
                          <strong><?php esc_html_e('Pay What You Want', 'project-hub-suite'); ?></strong>
                          <span><?php esc_html_e('Let buyers choose their amount above your minimum floor.', 'project-hub-suite'); ?></span>
                        </label>
                      </div>
                    </div>

                    <div class="phs-wiz-grid-2">
                      <div class="phs-wiz-field">
                        <label for="phsWizPayPrice"><?php printf(esc_html__('Regular / Suggested Price (%s)', 'project-hub-suite'), esc_html($currency)); ?></label>
                        <input id="phsWizPayPrice" name="phs_pay_price" type="number" step="0.01" min="0" value="<?php echo esc_attr(number_format((float) $pw['regular_price'], 2, '.', '')); ?>" />
                      </div>
                      <div class="phs-wiz-field" id="phsWizMinPriceWrap" style="<?php echo $pw['mode'] === 'pwyw' ? '' : 'display:none;'; ?>">
                        <label for="phsWizPayMinPrice"><?php printf(esc_html__('Minimum Price (%s — 0.00 allows free)', 'project-hub-suite'), esc_html($currency)); ?></label>
                        <input id="phsWizPayMinPrice" name="phs_pay_min_price" type="number" step="0.01" min="0" value="<?php echo esc_attr(number_format((float) $pw['min_price'], 2, '.', '')); ?>" />
                      </div>
                    </div>

                    <div class="phs-wiz-grid-2">
                      <div class="phs-wiz-field">
                        <label for="phsWizPayBtnLabel"><?php esc_html_e('Pay Button Label (optional override)', 'project-hub-suite'); ?></label>
                        <input id="phsWizPayBtnLabel" name="phs_pay_button_label" type="text" value="<?php echo esc_attr($raw_btn_label); ?>" placeholder="<?php echo esc_attr($default_label); ?>" />
                      </div>
                      <div class="phs-wiz-field" style="display:flex; flex-direction:column; justify-content:center; gap:8px;">
                        <label class="phs-wiz-inline-check">
                          <input id="phsWizGateManifest" name="phs_pay_gate_manifest" type="checkbox" value="1" <?php checked($pw['gate_manifest']); ?> />
                          <span><?php esc_html_e('Hide Step 2 Manifest Downloads behind paywall', 'project-hub-suite'); ?></span>
                        </label>
                        <label class="phs-wiz-inline-check">
                          <input id="phsWizAllowDisc" name="phs_allow_discounts" type="checkbox" value="1" <?php checked($pw['allow_discounts']); ?> />
                          <span><?php esc_html_e('Allow Discount Codes', 'project-hub-suite'); ?></span>
                        </label>
                      </div>
                    </div>

                    <div class="phs-wiz-field">
                      <label for="phsWizPayDesc"><?php esc_html_e('Paywall Pitch / Description (optional)', 'project-hub-suite'); ?></label>
                      <textarea id="phsWizPayDesc" name="phs_pay_description" rows="2" placeholder="Get instant access to the full package and support continued development..."><?php echo esc_textarea($pw['description']); ?></textarea>
                    </div>

                    <label class="phs-wiz-inline-check" style="margin:10px 0;">
                      <input id="phsWizSaleEnabled" name="phs_sale_enabled" type="checkbox" value="1" <?php checked($pw['sale_enabled']); ?> />
                      <strong><?php esc_html_e('Put this download on Sale', 'project-hub-suite'); ?></strong>
                    </label>

                    <div id="phsWizSaleFields" class="phs-wiz-grid-2" style="<?php echo $pw['sale_enabled'] ? '' : 'display:none;'; ?>">
                      <div class="phs-wiz-field">
                        <label for="phsWizSalePrice"><?php printf(esc_html__('Sale Price (%s)', 'project-hub-suite'), esc_html($currency)); ?></label>
                        <input id="phsWizSalePrice" name="phs_sale_price" type="number" step="0.01" min="0" value="<?php echo $raw_sale_price !== '' ? esc_attr(number_format((float) $raw_sale_price, 2, '.', '')) : ''; ?>" placeholder="e.g. 5.00" />
                      </div>
                      <div class="phs-wiz-field">
                        <label for="phsWizSaleLabel"><?php esc_html_e('Sale Badge Text', 'project-hub-suite'); ?></label>
                        <input id="phsWizSaleLabel" name="phs_sale_label" type="text" value="<?php echo esc_attr($raw_sale_label); ?>" placeholder="e.g. 50% OFF Launch Sale" />
                      </div>
                      <div class="phs-wiz-field">
                        <label for="phsWizSaleStart"><?php esc_html_e('Sale Starts (optional)', 'project-hub-suite'); ?></label>
                        <input id="phsWizSaleStart" name="phs_sale_start" type="datetime-local" value="<?php echo esc_attr($pw['sale_start']); ?>" />
                      </div>
                      <div class="phs-wiz-field">
                        <label for="phsWizSaleEnd"><?php esc_html_e('Sale Ends (optional)', 'project-hub-suite'); ?></label>
                        <input id="phsWizSaleEnd" name="phs_sale_end" type="datetime-local" value="<?php echo esc_attr($pw['sale_end']); ?>" />
                      </div>
                    </div>

                    <div class="phs-wiz-subcard" style="margin-top:14px;">
                      <h3><?php esc_html_e('Download Access Duration', 'project-hub-suite'); ?></h3>
                      <div class="phs-wiz-grid-2">
                        <div class="phs-wiz-field" style="margin-bottom:0;">
                          <label for="phsWizDurMode"><?php esc_html_e('How long does the buyer keep download access?', 'project-hub-suite'); ?></label>
                          <select id="phsWizDurMode" name="phs_unlock_duration_mode" style="width:100%;">
                            <option value="global" <?php selected($pw['unlock_duration_mode'], 'global'); ?>><?php esc_html_e('Use Global Default', 'project-hub-suite'); ?></option>
                            <option value="forever" <?php selected($pw['unlock_duration_mode'], 'forever'); ?>><?php esc_html_e('Lifetime / Own Forever (Never Expires)', 'project-hub-suite'); ?></option>
                            <option value="relative" <?php selected($pw['unlock_duration_mode'], 'relative'); ?>><?php esc_html_e('Custom Duration (Hours / Days / Weeks / Months / Years)', 'project-hub-suite'); ?></option>
                            <option value="fixed_date" <?php selected($pw['unlock_duration_mode'], 'fixed_date'); ?>><?php esc_html_e('Fixed Expiration Date (Limited-Time Project)', 'project-hub-suite'); ?></option>
                          </select>
                        </div>

                        <div class="phs-wiz-field" id="phsWizDurRelativeWrap" style="margin-bottom:0; <?php echo $pw['unlock_duration_mode'] === 'relative' ? '' : 'display:none;'; ?>">
                          <label for="phsWizDurVal"><?php esc_html_e('Duration Length', 'project-hub-suite'); ?></label>
                          <div style="display:flex; gap:8px;">
                            <input id="phsWizDurVal" name="phs_unlock_duration_value" type="number" step="1" min="1" value="<?php echo (int) $pw['unlock_duration_value']; ?>" style="width:90px;" />
                            <select id="phsWizDurUnit" name="phs_unlock_duration_unit" style="flex:1;">
                              <option value="hours" <?php selected($pw['unlock_duration_unit'], 'hours'); ?>><?php esc_html_e('Hours', 'project-hub-suite'); ?></option>
                              <option value="days" <?php selected($pw['unlock_duration_unit'], 'days'); ?>><?php esc_html_e('Days', 'project-hub-suite'); ?></option>
                              <option value="weeks" <?php selected($pw['unlock_duration_unit'], 'weeks'); ?>><?php esc_html_e('Weeks', 'project-hub-suite'); ?></option>
                              <option value="months" <?php selected($pw['unlock_duration_unit'], 'months'); ?>><?php esc_html_e('Months', 'project-hub-suite'); ?></option>
                              <option value="years" <?php selected($pw['unlock_duration_unit'], 'years'); ?>><?php esc_html_e('Years', 'project-hub-suite'); ?></option>
                            </select>
                          </div>
                        </div>

                        <div class="phs-wiz-field" id="phsWizDurFixedWrap" style="margin-bottom:0; <?php echo $pw['unlock_duration_mode'] === 'fixed_date' ? '' : 'display:none;'; ?>">
                          <label for="phsWizDurFixed"><?php esc_html_e('Expires On (Site Timezone)', 'project-hub-suite'); ?></label>
                          <input id="phsWizDurFixed" name="phs_unlock_expires_at" type="datetime-local" value="<?php echo esc_attr($pw['unlock_expires_at']); ?>" />
                        </div>
                      </div>
                    </div>
                  </div>
                </section>

                <!-- STEP 4: SHOWCASE (ABOUT CARDS, CAPABILITIES & SCREENSHOTS) -->
                <section class="phs-wiz-pane" data-wiz-step="4">
                  <div class="phs-wiz-tip">
                    <strong><?php esc_html_e('Tip:', 'project-hub-suite'); ?></strong>
                    <?php esc_html_e('Highlight your project with two About cards, a grid of Core Capabilities, and Screenshots picked straight from your WordPress Media Library.', 'project-hub-suite'); ?>
                  </div>

                  <div class="phs-wiz-grid-2">
                    <div class="phs-wiz-subcard">
                      <h3><?php esc_html_e('About Card 1 (optional)', 'project-hub-suite'); ?></h3>
                      <div class="phs-wiz-field">
                        <label for="phsWizAbout1Title"><?php esc_html_e('Title', 'project-hub-suite'); ?></label>
                        <input id="phsWizAbout1Title" name="phs_about_1_title" type="text" value="<?php echo esc_attr($m['about_1_title']); ?>" placeholder="e.g. Unified Workflow" />
                      </div>
                      <div class="phs-wiz-field">
                        <label for="phsWizAbout1Body"><?php esc_html_e('Description', 'project-hub-suite'); ?></label>
                        <textarea id="phsWizAbout1Body" name="phs_about_1_body" rows="3" placeholder="Explain the core problem this project solves..."><?php echo esc_textarea($m['about_1_body']); ?></textarea>
                      </div>
                    </div>

                    <div class="phs-wiz-subcard">
                      <h3><?php esc_html_e('About Card 2 (optional)', 'project-hub-suite'); ?></h3>
                      <div class="phs-wiz-field">
                        <label for="phsWizAbout2Title"><?php esc_html_e('Title', 'project-hub-suite'); ?></label>
                        <input id="phsWizAbout2Title" name="phs_about_2_title" type="text" value="<?php echo esc_attr($m['about_2_title']); ?>" placeholder="e.g. Hardware &amp; Ecosystem" />
                      </div>
                      <div class="phs-wiz-field">
                        <label for="phsWizAbout2Body"><?php esc_html_e('Description', 'project-hub-suite'); ?></label>
                        <textarea id="phsWizAbout2Body" name="phs_about_2_body" rows="3" placeholder="Highlight platform support, integrations, or architecture..."><?php echo esc_textarea($m['about_2_body']); ?></textarea>
                      </div>
                    </div>
                  </div>

                  <div class="phs-wiz-subcard" style="margin-top:14px;">
                    <div class="phs-wiz-subcard-head">
                      <h3><?php esc_html_e('Core Capabilities', 'project-hub-suite'); ?></h3>
                      <button type="button" id="phsWizAddCap" class="button button-secondary">+ <?php esc_html_e('Add Capability', 'project-hub-suite'); ?></button>
                    </div>
                    <div id="phsWizCapList" class="phs-wiz-repeater"></div>
                  </div>

                  <div class="phs-wiz-subcard" style="margin-top:14px;">
                    <div class="phs-wiz-subcard-head">
                      <h3><?php esc_html_e('Screenshots Gallery', 'project-hub-suite'); ?></h3>
                      <button type="button" id="phsWizAddShot" class="button button-secondary">+ <?php esc_html_e('Add Screenshot', 'project-hub-suite'); ?></button>
                    </div>
                    <div id="phsWizShotList" class="phs-wiz-repeater"></div>
                  </div>
                </section>

                <!-- STEP 5: REVIEW & SAVE -->
                <section class="phs-wiz-pane" data-wiz-step="5">
                  <div class="phs-wiz-tip">
                    <strong><?php esc_html_e('Ready to save!', 'project-hub-suite'); ?></strong>
                    <?php esc_html_e('Review your Project Portal summary below. Publish immediately, save as a draft, or fill the standard WordPress editor to customize blocks further.', 'project-hub-suite'); ?>
                  </div>

                  <div id="phsWizSummary" class="phs-wiz-summary"></div>
                </section>
              </div>

              <footer class="phs-wiz-footer">
                <button type="button" id="phsWizPrevBtn" class="button button-large" style="visibility:hidden;">
                  &larr; <?php esc_html_e('Back', 'project-hub-suite'); ?>
                </button>

                <div class="phs-wiz-footer-right">
                  <button type="button" id="phsWizNextBtn" class="button button-primary button-large">
                    <?php esc_html_e('Next Step', 'project-hub-suite'); ?> &rarr;
                  </button>

                  <div id="phsWizFinalActions" class="phs-wiz-final-actions" style="display:none;">
                    <button type="button" id="phsWizFillEditorBtn" class="button button-large">
                      <?php esc_html_e('Fill Editor &amp; Continue', 'project-hub-suite'); ?>
                    </button>
                    <button type="button" id="phsWizDraftBtn" class="button button-secondary button-large">
                      <?php esc_html_e('Save as Draft', 'project-hub-suite'); ?>
                    </button>
                    <?php if ($can_publish): ?>
                      <button type="button" id="phsWizPublishBtn" class="button button-primary button-large">
                        &#128640; <?php
                        if ($is_private) {
                            esc_html_e('Update Project (Private)', 'project-hub-suite');
                        } elseif ($is_edit) {
                            esc_html_e('Update &amp; Publish Project', 'project-hub-suite');
                        } else {
                            esc_html_e('Publish Project Page', 'project-hub-suite');
                        }
                        ?>
                      </button>
                    <?php endif; ?>
                  </div>
                </div>
              </footer>
            </form>
          </div>
        </div>
        <?php
    }

    public static function handle_wizard_create(): void {
        check_admin_referer('phs_wizard_create');
        if (!current_user_can('edit_posts')) {
            wp_die(esc_html__('Permission denied.', 'project-hub-suite'));
        }

        $title = sanitize_text_field(wp_unslash((string) ($_POST['phs_post_title'] ?? '')));
        if ($title === '') {
            $title = __('Untitled Project', 'project-hub-suite');
        }

        $raw_content = wp_unslash((string) ($_POST['phs_post_content'] ?? ''));
        $content     = current_user_can('unfiltered_html') ? $raw_content : wp_kses_post($raw_content);
        $mode        = sanitize_text_field(wp_unslash((string) ($_POST['phs_publish_mode'] ?? 'draft')));
        $status      = ($mode === 'publish' && current_user_can('publish_posts')) ? 'publish' : 'draft';

        $edit_post_id  = (int) ($_POST['phs_edit_post_id'] ?? 0);
        $auto_draft_id = (int) ($_POST['phs_auto_draft_id'] ?? 0);
        $post_id       = 0;

        if ($edit_post_id > 0) {
            $existing = get_post($edit_post_id);
            if (
                !$existing instanceof WP_Post
                || $existing->post_type !== PHS_CPT
                || !current_user_can('edit_post', $edit_post_id)
            ) {
                wp_die(esc_html__('Permission denied.', 'project-hub-suite'));
            }
            // Never silently turn a private project public via the wizard
            if ($existing->post_status === 'private' && $status === 'publish') {
                $status = 'private';
            }
            $updated = wp_update_post([
                'ID'           => $edit_post_id,
                'post_title'   => $title,
                'post_content' => $content,
                'post_status'  => $status,
            ], true);
            if (is_wp_error($updated)) {
                wp_die(esc_html($updated->get_error_message()));
            }
            $post_id = (int) $updated;
        } elseif ($auto_draft_id > 0) {
            $existing = get_post($auto_draft_id);
            if (
                $existing instanceof WP_Post
                && $existing->post_type === PHS_CPT
                && $existing->post_status === 'auto-draft'
                && current_user_can('edit_post', $auto_draft_id)
            ) {
                $updated = wp_update_post([
                    'ID'           => $auto_draft_id,
                    'post_title'   => $title,
                    'post_content' => $content,
                    'post_status'  => $status,
                ], true);
                if (!is_wp_error($updated)) {
                    $post_id = (int) $updated;
                }
            }
        }

        if ($post_id <= 0) {
            $inserted = wp_insert_post([
                'post_type'    => PHS_CPT,
                'post_title'   => $title,
                'post_content' => $content,
                'post_status'  => $status,
                'post_author'  => get_current_user_id(),
            ], true);
            if (is_wp_error($inserted)) {
                wp_die(esc_html($inserted->get_error_message()));
            }
            $post_id = (int) $inserted;
        }

        PHS_CPT::save_project_meta_from_array($post_id, $_POST);

        $edit_url = get_edit_post_link($post_id, 'raw');
        if (!$edit_url) {
            $edit_url = admin_url('post.php?post=' . $post_id . '&action=edit');
        }
        wp_safe_redirect(add_query_arg('phs_wizard_created', $status, $edit_url));
        exit;
    }
}
