<?php
/**
 * Tabbed Frontend Project Portal Renderer & Shortcodes (`[project_hub]`).
 *
 * Automatically renders on single `phs_project` posts (and via `[project_hub id="123"]` on any page)
 * with 4 shareable tabs (?tab=overview | ?tab=downloads | ?tab=tracker | ?tab=donate).
 *
 * @package PHS
 */

if (!defined('ABSPATH')) {
    exit;
}

class PHS_Renderer {

    private static bool $rendering_portal = false;

    public static function init(): void {
        add_filter('the_content', [__CLASS__, 'filter_project_content'], 20);
        add_shortcode('project_hub', [__CLASS__, 'render_shortcode']);
        add_shortcode('project_hub_paywall', [__CLASS__, 'render_paywall_shortcode']);
        add_action('wp_enqueue_scripts', [__CLASS__, 'register_assets']);
    }

    public static function register_assets(): void {
        wp_register_style(
            'phs-frontend',
            PHS_PLUGIN_URL . 'assets/css/phs-frontend.css',
            [],
            PHS_VERSION
        );
        wp_register_script(
            'phs-chartjs',
            'https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js',
            [],
            '4.4.7',
            true
        );
        wp_register_script(
            'phs-portal',
            PHS_PLUGIN_URL . 'assets/js/phs-portal.js',
            ['phs-chartjs'],
            PHS_VERSION,
            true
        );
    }

    public static function filter_project_content(string $content): string {
        if (self::$rendering_portal || !is_singular(PHS_CPT) || !in_the_loop() || !is_main_query()) {
            return $content;
        }
        if (post_password_required(get_the_ID())) {
            return $content;
        }
        return self::render_portal(get_the_ID(), $content);
    }

    public static function render_shortcode($atts = []): string {
        if (self::$rendering_portal) {
            return '';
        }
        $a   = shortcode_atts(['id' => 0], is_array($atts) ? $atts : [], 'project_hub');
        $pid = (int) $a['id'];
        if ($pid <= 0) {
            $pid = get_the_ID();
        }
        if ($pid <= 0) {
            return '';
        }
        $post = get_post($pid);
        if (!$post || $post->post_type !== PHS_CPT) {
            return '';
        }
        if ($post->post_status !== 'publish' && !current_user_can('read_post', $pid)) {
            return '';
        }
        if (post_password_required($post)) {
            return get_the_password_form($post);
        }
        self::$rendering_portal = true;
        try {
            $content_html = apply_filters('the_content', $post->post_content);
            return self::render_portal($pid, $content_html);
        } finally {
            self::$rendering_portal = false;
        }
    }

    public static function render_paywall_shortcode($atts = []): string {
        $a   = shortcode_atts(['id' => 0], is_array($atts) ? $atts : [], 'project_hub_paywall');
        $pid = (int) $a['id'];
        if ($pid <= 0) {
            $pid = get_the_ID();
        }
        if ($pid <= 0 || get_post_type($pid) !== PHS_CPT) {
            return '';
        }
        if (get_post_status($pid) !== 'publish' && !current_user_can('read_post', $pid)) {
            return '';
        }
        if (post_password_required($pid)) {
            return get_the_password_form($pid);
        }
        $paywall      = PHS_Paywall::get_public_config($pid);
        $opts         = phs_get_settings();
        $paypal_ready = trim((string) ($opts['client_id'] ?? '')) !== '' && trim((string) ($opts['client_id'] ?? '')) !== 'YOUR_PAYPAL_CLIENT_ID';
        $paypal_env   = (($opts['environment'] ?? 'sandbox') === 'live') ? 'live' : 'sandbox';

        self::enqueue_portal_assets($pid, '', $paywall);

        ob_start();
        ?>
        <div class="phs-portal phs-portal-compact" data-project-id="<?php echo (int) $pid; ?>">
          <?php if (!$paywall['enabled']): ?>
            <div class="phs-banner phs-warn show"><?php esc_html_e('Paywall is not enabled for this project.', 'project-hub-suite'); ?></div>
          <?php else: ?>
            <?php self::render_paywall_markup($pid, $paywall, $paypal_ready, $paypal_env); ?>
          <?php endif; ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    private static function enqueue_portal_assets(int $project_id, string $manifest_url, ?array $paywall = null): void {
        wp_enqueue_style('phs-frontend');
        wp_enqueue_script('phs-chartjs');

        $opts     = phs_get_settings();
        $clientId = trim((string) ($opts['client_id'] ?? ''));
        $currency = strtoupper(trim((string) ($opts['currency'] ?? 'USD')));

        if ($clientId !== '' && $clientId !== 'YOUR_PAYPAL_CLIENT_ID') {
            $sdk_url = sprintf(
                'https://www.paypal.com/sdk/js?client-id=%s&currency=%s&intent=capture',
                rawurlencode($clientId),
                rawurlencode($currency)
            );
            wp_enqueue_script('phs-paypal-sdk', $sdk_url, [], null, true);
        }

        if ($paywall === null) {
            $paywall = PHS_Paywall::get_public_config($project_id);
        }

        // Never expose manifest_url before unlock when paywall gates the manifest
        $public_manifest_url = (!empty($paywall['enabled']) && !empty($paywall['gate_manifest']))
            ? ''
            : $manifest_url;

        wp_enqueue_script('phs-portal');
        wp_localize_script('phs-portal', 'PhsPortalConfig', [
            'projectId'   => $project_id,
            'restBase'    => esc_url_raw(rest_url('project-hub/v1/')),
            'nonce'       => wp_create_nonce('wp_rest'),
            'currency'    => $currency,
            'minAmount'   => (float) ($opts['min_amount'] ?? 1.00),
            'maxAmount'   => (float) ($opts['max_amount'] ?? 10000.00),
            'manifestUrl' => $public_manifest_url,
            'paywall'     => $paywall,
        ]);
    }

    private static function render_paywall_markup(int $project_id, array $paywall, bool $paypal_ready, string $paypal_env): void {
        $currency      = esc_html($paywall['currency']);
        $is_pwyw       = $paywall['mode'] === 'pwyw';
        $sale_active   = !empty($paywall['sale_active']);
        $regular_price = (float) $paywall['regular_price'];
        $eff_price     = (float) $paywall['effective_price'];
        $eff_min       = (float) $paywall['effective_min_price'];
        $title         = get_the_title($project_id);
        ?>
        <div id="phsPaywallGate" class="phs-card phs-paywall-card">
          <div class="phs-paywall-head">
            <span class="phs-lock-pill">&#128274; <?php esc_html_e('Protected Download', 'project-hub-suite'); ?></span>
            <?php if ($sale_active): ?>
              <span class="phs-sale-badge"><?php echo esc_html($paywall['sale_label']); ?></span>
            <?php endif; ?>
            <?php if ($is_pwyw): ?>
              <span class="phs-pwyw-badge"><?php esc_html_e('Pay What You Want', 'project-hub-suite'); ?></span>
            <?php endif; ?>
            <?php if (!empty($paywall['duration_label'])): ?>
              <span class="phs-pill"><?php echo esc_html($paywall['duration_label']); ?></span>
            <?php endif; ?>
          </div>

          <h2><?php echo esc_html($paywall['button_label']); ?> &mdash; <?php echo esc_html($title); ?></h2>
          <?php if (!empty($paywall['is_offer_expired'])): ?>
            <div class="phs-banner phs-err show" style="margin-top:12px;">
              <?php esc_html_e('This limited-time download has ended and is no longer available for purchase or unlock.', 'project-hub-suite'); ?>
            </div>
          </div>
          <?php return; endif; ?>
          <?php if ($paywall['description'] !== ''): ?>
            <p class="phs-sub"><?php echo nl2br(esc_html($paywall['description'])); ?></p>
          <?php else: ?>
            <p class="phs-sub"><?php esc_html_e('Complete checkout or apply a valid discount code to unlock instant download access.', 'project-hub-suite'); ?></p>
          <?php endif; ?>

          <div class="phs-price-row">
            <?php if ($sale_active && $regular_price > $eff_price): ?>
              <span class="phs-price-strike"><?php echo esc_html(number_format($regular_price, 2) . ' ' . $currency); ?></span>
            <?php endif; ?>
            <span class="phs-price-current" id="phsPayHeadlinePrice">
              <?php if ($eff_price <= 0): ?>
                <?php esc_html_e('FREE', 'project-hub-suite'); ?>
              <?php else: ?>
                <?php echo esc_html(number_format($eff_price, 2) . ' ' . $currency); ?>
              <?php endif; ?>
            </span>
            <?php if ($is_pwyw): ?>
              <span class="phs-price-note">
                <?php
                if ($eff_min <= 0) {
                    esc_html_e('(Suggested — enter $0 or any amount)', 'project-hub-suite');
                } else {
                    printf(esc_html__('(Suggested — minimum %s)', 'project-hub-suite'), esc_html(number_format($eff_min, 2) . ' ' . $currency));
                }
                ?>
              </span>
            <?php endif; ?>
          </div>

          <?php if ($is_pwyw): ?>
            <div class="phs-pwyw-box">
              <div class="phs-preset-row phs-pwyw-presets">
                <?php
                $presets = array_unique(array_filter([
                    $eff_min,
                    $eff_price,
                    max($eff_min, round($eff_price * 1.5, 2)),
                    max($eff_min, round($eff_price * 2, 2)),
                ], static fn($v) => $v >= $eff_min));
                sort($presets);
                if (count($presets) < 2) {
                    $presets = [$eff_min, max($eff_min + 5, 5), max($eff_min + 10, 10), max($eff_min + 25, 25)];
                }
                foreach ($presets as $pamt):
                    $is_active = abs($pamt - $eff_price) < 0.005;
                    ?>
                    <button type="button" class="phs-preset-btn <?php echo $is_active ? 'active' : ''; ?>" data-pwyw-amt="<?php echo esc_attr(number_format((float) $pamt, 2, '.', '')); ?>">
                      <?php echo $pamt <= 0 ? esc_html__('Free ($0)', 'project-hub-suite') : esc_html(number_format((float) $pamt, 2) . ' ' . $currency); ?>
                    </button>
                <?php endforeach; ?>
              </div>
              <label class="phs-label" for="phsPayCustomAmount">
                <?php printf(esc_html__('Name Your Price (%s)', 'project-hub-suite'), $currency); ?>
              </label>
              <input id="phsPayCustomAmount" type="number" step="0.01" min="<?php echo esc_attr(number_format($eff_min, 2, '.', '')); ?>" value="<?php echo esc_attr(number_format($eff_price, 2, '.', '')); ?>" />
            </div>
          <?php endif; ?>

          <?php if (!empty($paywall['allow_discounts'])): ?>
            <div class="phs-discount-box">
              <label class="phs-label" for="phsDiscountInput"><?php esc_html_e('Discount Code', 'project-hub-suite'); ?></label>
              <div class="phs-discount-row">
                <input id="phsDiscountInput" type="text" maxlength="64" placeholder="<?php esc_attr_e('Enter promo / discount code', 'project-hub-suite'); ?>" />
                <button type="button" id="phsApplyDiscountBtn" class="phs-btn"><?php esc_html_e('Apply', 'project-hub-suite'); ?></button>
              </div>
              <div id="phsDiscountAppliedWrap" class="phs-discount-pill" style="display:none;">
                <span id="phsDiscountAppliedText"></span>
                <button type="button" id="phsRemoveDiscountBtn" class="phs-discount-remove">&times; <?php esc_html_e('Remove', 'project-hub-suite'); ?></button>
              </div>
            </div>
          <?php endif; ?>

          <div class="phs-pay-summary">
            <div class="phs-pay-summary-row">
              <span><?php esc_html_e('Subtotal', 'project-hub-suite'); ?></span>
              <strong id="phsPaySubtotal"><?php echo esc_html(number_format($eff_price, 2) . ' ' . $currency); ?></strong>
            </div>
            <div class="phs-pay-summary-row phs-pay-discount-line" id="phsPayDiscountRow" style="display:none;">
              <span id="phsPayDiscountLabel"><?php esc_html_e('Discount', 'project-hub-suite'); ?></span>
              <strong id="phsPayDiscountAmt">-0.00</strong>
            </div>
            <div class="phs-pay-summary-row phs-pay-total-row">
              <span><?php esc_html_e('Total Due', 'project-hub-suite'); ?></span>
              <strong id="phsPayTotal"><?php echo $eff_price <= 0 ? esc_html__('FREE', 'project-hub-suite') : esc_html(number_format($eff_price, 2) . ' ' . $currency); ?></strong>
            </div>
          </div>

          <div id="phsPaywallBanner" class="phs-banner"></div>

          <div id="phsPayFreeWrap" style="margin-top:14px; <?php echo $eff_price <= 0 ? '' : 'display:none;'; ?>">
            <button type="button" id="phsUnlockFreeBtn" class="phs-btn phs-btn-primary" style="width:100%; padding:12px 18px; font-size:1rem;">
              &#128275; <?php esc_html_e('Unlock Free Download', 'project-hub-suite'); ?>
            </button>
          </div>

          <div id="phsPayPaidWrap" style="margin-top:14px; <?php echo $eff_price <= 0 ? 'display:none;' : ''; ?>">
            <?php if (!$paypal_ready): ?>
              <div class="phs-banner phs-warn show">
                <strong>PayPal Setup Required:</strong> Configure PayPal Client ID &amp; Secret under <code>Project Hub &rarr; PayPal &amp; Pay Button</code> in WP Admin.
              </div>
            <?php else: ?>
              <div id="phsPaywallPaypalButtons"></div>
              <?php if ($paypal_env === 'sandbox'): ?>
                <div style="font-size:0.78rem; color:var(--phs-amber); text-align:center; margin-top:6px;">PayPal Sandbox Mode Active</div>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        </div>

        <div id="phsUnlockedBox" class="phs-card phs-unlocked-box" style="display:none; margin-bottom:22px;">
          <div class="phs-paywall-head">
            <span class="phs-unlock-pill">&#128275; <?php esc_html_e('Download Unlocked', 'project-hub-suite'); ?></span>
          </div>
          <h2><?php esc_html_e('Thank you! Your download is ready.', 'project-hub-suite'); ?></h2>
          <p class="phs-sub" id="phsUnlockedNote"><?php esc_html_e('Use the download button(s) below to get your files.', 'project-hub-suite'); ?></p>
          <div class="phs-btn-row" id="phsUnlockedDirectWrap" style="display:none; margin-top:8px;">
            <a id="phsUnlockedDirectLink" class="phs-btn phs-btn-primary" href="#" rel="noopener"><?php echo esc_html($paywall['download_label']); ?></a>
          </div>
          <div id="phsUnlockedManifestGrid" class="phs-grid-3" style="display:none; margin-top:16px;"></div>
        </div>
        <?php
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

    /**
     * Safe, self-contained Markdown-to-HTML converter for README.md and HELP.md.
     * Escapes all raw HTML first and only allows http/https links.
     */
    public static function render_markdown(string $md): string {
        $md = trim(str_replace(["\r\n", "\r"], "\n", $md));
        if ($md === '') {
            return '';
        }

        $lines    = explode("\n", $md);
        $out      = [];
        $in_code  = false;
        $code_buf = [];
        $in_ul    = false;
        $in_ol    = false;

        $close_lists = static function () use (&$out, &$in_ul, &$in_ol): void {
            if ($in_ul) {
                $out[] = '</ul>';
                $in_ul = false;
            }
            if ($in_ol) {
                $out[] = '</ol>';
                $in_ol = false;
            }
        };

        $format_inline = static function (string $text): string {
            $escaped = esc_html($text);
            // Protect inline code spans from link/bold/italic replacements
            $code_slots = [];
            $escaped    = preg_replace_callback(
                '/`([^`]+)`/',
                static function ($m) use (&$code_slots) {
                    $key              = "\x01PHSCODE" . count($code_slots) . "\x02";
                    $code_slots[$key] = '<code>' . $m[1] . '</code>';
                    return $key;
                },
                $escaped
            ) ?? $escaped;
            // Links [label](https://...)
            $escaped = preg_replace_callback(
                '/\[([^\]]+)\]\((https?:\/\/[^\s\)]+)\)/i',
                static fn($m) => '<a href="' . esc_url(html_entity_decode($m[2], ENT_QUOTES, 'UTF-8')) . '" target="_blank" rel="noopener">' . $m[1] . '</a>',
                $escaped
            ) ?? $escaped;
            // Bold & italic
            $escaped = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $escaped) ?? $escaped;
            $escaped = preg_replace('/\*([^*]+)\*/', '<em>$1</em>', $escaped) ?? $escaped;
            // Restore inline code spans
            if (!empty($code_slots)) {
                $escaped = strtr($escaped, $code_slots);
            }
            return $escaped;
        };

        foreach ($lines as $line) {
            if (preg_match('/^```/', trim($line))) {
                $close_lists();
                if (!$in_code) {
                    $in_code  = true;
                    $code_buf = [];
                } else {
                    $out[]   = '<pre class="phs-md-pre"><code>' . esc_html(implode("\n", $code_buf)) . '</code></pre>';
                    $in_code = false;
                }
                continue;
            }
            if ($in_code) {
                $code_buf[] = $line;
                continue;
            }

            $trim = trim($line);
            if ($trim === '') {
                $close_lists();
                continue;
            }
            if (preg_match('/^(---+|\*\*\*+|___+)$/', $trim)) {
                $close_lists();
                $out[] = '<hr class="phs-md-hr" />';
                continue;
            }
            if (preg_match('/^(#{1,6})\s+(.+)$/', $trim, $m)) {
                $close_lists();
                $lvl   = min(6, max(2, strlen($m[1]) + 1));
                $out[] = '<h' . $lvl . '>' . $format_inline($m[2]) . '</h' . $lvl . '>';
                continue;
            }
            if (preg_match('/^>\s?(.*)$/', $trim, $m)) {
                $close_lists();
                $out[] = '<blockquote class="phs-md-quote">' . $format_inline($m[1]) . '</blockquote>';
                continue;
            }
            if (preg_match('/^[-*+]\s+(.+)$/', $trim, $m)) {
                if ($in_ol) {
                    $out[] = '</ol>';
                    $in_ol = false;
                }
                if (!$in_ul) {
                    $out[] = '<ul>';
                    $in_ul = true;
                }
                $out[] = '<li>' . $format_inline($m[1]) . '</li>';
                continue;
            }
            if (preg_match('/^\d+\.\s+(.+)$/', $trim, $m)) {
                if ($in_ul) {
                    $out[] = '</ul>';
                    $in_ul = false;
                }
                if (!$in_ol) {
                    $out[] = '<ol>';
                    $in_ol = true;
                }
                $out[] = '<li>' . $format_inline($m[1]) . '</li>';
                continue;
            }

            $close_lists();
            $out[] = '<p>' . $format_inline($trim) . '</p>';
        }

        if ($in_code) {
            $out[] = '<pre class="phs-md-pre"><code>' . esc_html(implode("\n", $code_buf)) . '</code></pre>';
        }
        $close_lists();

        return wp_kses_post(implode("\n", $out));
    }

    public static function render_portal(int $project_id, string $editor_html = ''): string {
        self::$rendering_portal = true;

        $m              = PHS_CPT::get_project_meta($project_id);
        $paywall        = PHS_Paywall::get_public_config($project_id);
        $paywall_full   = PHS_Paywall::get_config($project_id);
        $opts           = phs_get_settings();
        $currency       = strtoupper(trim((string) ($opts['currency'] ?? 'USD')));
        $paypal_ready   = trim((string) ($opts['client_id'] ?? '')) !== '' && trim((string) ($opts['client_id'] ?? '')) !== 'YOUR_PAYPAL_CLIENT_ID';
        $paypal_env     = (($opts['environment'] ?? 'sandbox') === 'live') ? 'live' : 'sandbox';
        $has_manifest   = $m['manifest_url'] !== '';
        $has_direct_dl  = $paywall_full['download_url'] !== '';
        $pay_enabled    = !empty($paywall['enabled']);
        $gate_manifest  = $pay_enabled && !empty($paywall['gate_manifest']);
        $has_downloads  = $has_manifest || $has_direct_dl || $pay_enabled;
        $has_help_md    = trim($m['help_md']) !== '';
        $has_readme_md  = trim($m['readme_md']) !== '';
        $capabilities   = self::parse_lines($m['capabilities'], 2);
        $screenshots    = self::parse_lines($m['screenshots'], 3);
        $title          = get_the_title($project_id);

        self::enqueue_portal_assets($project_id, $m['manifest_url'], $paywall);

        ob_start();
        ?>
        <div class="phs-portal" data-project-id="<?php echo (int) $project_id; ?>">

          <!-- Hero Section -->
          <section class="phs-hero">
            <div class="phs-badge">
              <span class="phs-dot"></span>
              <span id="phsVersionPill"><?php echo esc_html($m['badge_text'] !== '' ? $m['badge_text'] : $title); ?></span>
            </div>
            <h1><?php echo esc_html($title); ?></h1>
            <?php if ($m['subtitle'] !== ''): ?>
              <p><?php echo esc_html($m['subtitle']); ?></p>
            <?php endif; ?>

            <div class="phs-hero-links">
              <?php if ($has_downloads): ?>
                <button type="button" class="phs-btn phs-btn-primary" data-phs-goto="downloads">
                  <?php echo $pay_enabled ? esc_html($paywall['button_label']) : esc_html__('Downloads & Releases', 'project-hub-suite'); ?> &rarr;
                </button>
              <?php endif; ?>
              <button type="button" class="phs-btn" data-phs-goto="tracker"><?php esc_html_e('Issues & Feature Requests', 'project-hub-suite'); ?></button>
              <button type="button" class="phs-btn phs-btn-accent" data-phs-goto="donate"><?php esc_html_e('Donate & Sponsor', 'project-hub-suite'); ?></button>
              <?php if ($has_help_md): ?>
                <button type="button" class="phs-btn" data-phs-goto="help"><?php esc_html_e('Help & Documentation', 'project-hub-suite'); ?></button>
              <?php elseif ($m['docs_url'] !== ''): ?>
                <a class="phs-btn" href="<?php echo esc_url($m['docs_url']); ?>" target="_blank" rel="noopener"><?php esc_html_e('Documentation', 'project-hub-suite'); ?> &nearr;</a>
              <?php endif; ?>
              <?php if ($m['github_url'] !== ''): ?>
                <a class="phs-btn" href="<?php echo esc_url($m['github_url']); ?>" target="_blank" rel="noopener">GitHub &nearr;</a>
              <?php endif; ?>
            </div>
          </section>

          <!-- Portal Navigation Tabs -->
          <nav class="phs-tabs" role="tablist">
            <button type="button" class="phs-tab is-active" data-phs-tab="overview" role="tab"><?php esc_html_e('Overview', 'project-hub-suite'); ?></button>
            <?php if ($has_downloads): ?>
              <button type="button" class="phs-tab" data-phs-tab="downloads" role="tab"><?php esc_html_e('Downloads & Patches', 'project-hub-suite'); ?></button>
            <?php endif; ?>
            <?php if ($has_help_md): ?>
              <button type="button" class="phs-tab" data-phs-tab="help" role="tab"><?php esc_html_e('Help & Docs', 'project-hub-suite'); ?></button>
            <?php endif; ?>
            <button type="button" class="phs-tab" data-phs-tab="tracker" role="tab">
              <?php esc_html_e('Issues & Features', 'project-hub-suite'); ?>
              <span class="phs-tab-count" id="phsTabTrackerCount">0</span>
            </button>
            <button type="button" class="phs-tab" data-phs-tab="donate" role="tab">
              <?php esc_html_e('Donate & Goals', 'project-hub-suite'); ?>
              <span class="phs-tab-count phs-tab-green" id="phsTabRaisedBadge">$0</span>
            </button>
          </nav>

          <!-- TAB 1: OVERVIEW -->
          <div class="phs-pane is-active" data-phs-pane="overview">
            <?php if ($m['donation_goal'] > 0): ?>
              <div class="phs-goal-banner">
                <div class="phs-goal-head">
                  <strong><?php esc_html_e('Project Funding Goal', 'project-hub-suite'); ?></strong>
                  <span><strong class="phs-js-raised">$0.00</strong> / <?php echo esc_html(number_format($m['donation_goal'], 2) . ' ' . $currency); ?> (<span class="phs-js-pct">0</span>%)</span>
                </div>
                <div class="phs-progress-track"><div class="phs-progress-fill phs-js-bar" style="width:0%;"></div></div>
              </div>
            <?php endif; ?>

            <?php if ($m['about_1_title'] !== '' || $m['about_2_title'] !== ''): ?>
              <div class="phs-grid-2">
                <?php if ($m['about_1_title'] !== '' || $m['about_1_body'] !== ''): ?>
                  <div class="phs-card">
                    <h2><?php echo esc_html($m['about_1_title']); ?></h2>
                    <p><?php echo nl2br(esc_html($m['about_1_body'])); ?></p>
                  </div>
                <?php endif; ?>
                <?php if ($m['about_2_title'] !== '' || $m['about_2_body'] !== ''): ?>
                  <div class="phs-card">
                    <h2><?php echo esc_html($m['about_2_title']); ?></h2>
                    <p><?php echo nl2br(esc_html($m['about_2_body'])); ?></p>
                  </div>
                <?php endif; ?>
              </div>
            <?php endif; ?>

            <?php if (!empty($screenshots)): ?>
              <h2 class="phs-section-title"><?php esc_html_e('Screenshots & Previews', 'project-hub-suite'); ?></h2>
              <div class="phs-grid-3">
                <?php foreach ($screenshots as $s): ?>
                  <figure class="phs-shot-card">
                    <div class="phs-shot-frame">
                      <img src="<?php echo esc_url($s[0]); ?>" alt="<?php echo esc_attr($s[1]); ?>" loading="lazy" />
                    </div>
                    <figcaption class="phs-shot-caption">
                      <h3><?php echo esc_html($s[1]); ?></h3>
                      <?php if ($s[2] !== ''): ?><p><?php echo esc_html($s[2]); ?></p><?php endif; ?>
                    </figcaption>
                  </figure>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>

            <?php if (!empty($capabilities)): ?>
              <h2 class="phs-section-title"><?php esc_html_e('Core Capabilities', 'project-hub-suite'); ?></h2>
              <div class="phs-feat-grid">
                <?php foreach ($capabilities as $cap): ?>
                  <div class="phs-feat">
                    <h3><?php echo esc_html($cap[0]); ?></h3>
                    <p><?php echo esc_html($cap[1]); ?></p>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>

            <?php if (trim(wp_strip_all_tags($editor_html)) !== ''): ?>
              <div class="phs-card phs-editor-content" style="margin-bottom:20px;">
                <?php echo wp_kses_post($editor_html); ?>
              </div>
            <?php endif; ?>

            <?php if ($has_readme_md): ?>
              <div class="phs-card phs-markdown-body" style="margin-bottom:20px;">
                <h2><?php esc_html_e('README', 'project-hub-suite'); ?></h2>
                <?php echo self::render_markdown($m['readme_md']); ?>
              </div>
            <?php endif; ?>

            <?php if ($m['license_notice'] !== ''): ?>
              <div class="phs-license-box">
                <strong><?php esc_html_e('License & Compatibility Notice:', 'project-hub-suite'); ?></strong>
                <?php echo nl2br(esc_html($m['license_notice'])); ?>
              </div>
            <?php endif; ?>
          </div>

          <!-- TAB 2: DOWNLOADS & MANIFEST -->
          <?php if ($has_downloads): ?>
          <div class="phs-pane" data-phs-pane="downloads">
            <?php if ($pay_enabled): ?>
              <?php self::render_paywall_markup($project_id, $paywall, $paypal_ready, $paypal_env); ?>
            <?php elseif ($has_direct_dl): ?>
              <div class="phs-card" style="margin-bottom:22px;">
                <h2><?php esc_html_e('Direct Download', 'project-hub-suite'); ?></h2>
                <p class="phs-sub"><?php esc_html_e('Download the latest package directly.', 'project-hub-suite'); ?></p>
                <div class="phs-btn-row">
                  <a class="phs-btn phs-btn-primary" href="<?php echo esc_url($paywall_full['download_url']); ?>" rel="noopener">
                    <?php echo esc_html($paywall_full['download_label']); ?>
                  </a>
                </div>
              </div>
            <?php endif; ?>

            <?php if ($has_manifest): ?>
            <div id="phsManifestWrap" <?php echo $gate_manifest ? 'style="display:none;"' : ''; ?>>
            <div id="phsDlError" class="phs-banner phs-err"></div>

            <div id="phsPlatformCards" class="phs-grid-3">
              <div class="phs-card">
                <h2><?php esc_html_e('Loading Releases…', 'project-hub-suite'); ?></h2>
                <p class="phs-sub"><?php esc_html_e('Fetching available OS builds and downloads from manifest.json…', 'project-hub-suite'); ?></p>
              </div>
            </div>

            <?php if ($m['companion_name'] !== '' && $m['companion_url'] !== ''): ?>
            <div class="phs-card" style="margin-bottom:22px;">
              <h2><?php echo esc_html($m['companion_name']); ?></h2>
              <p class="phs-sub"><?php esc_html_e('Official companion tool / addon repository.', 'project-hub-suite'); ?></p>
              <div class="phs-btn-row">
                <a class="phs-btn phs-btn-primary" href="<?php echo esc_url($m['companion_url']); ?>" target="_blank" rel="noopener"><?php esc_html_e('Open Companion Releases', 'project-hub-suite'); ?> &nearr;</a>
              </div>
            </div>
            <?php endif; ?>

            <div class="phs-grid-2">
              <div class="phs-card">
                <h2><?php esc_html_e('Update Manifest URL', 'project-hub-suite'); ?></h2>
                <div class="phs-url-box">
                  <input id="phsManifestInput" type="text" readonly value="<?php echo $gate_manifest ? '' : esc_attr($m['manifest_url']); ?>" />
                  <button type="button" id="phsCopyManifest" class="phs-btn"><?php esc_html_e('Copy', 'project-hub-suite'); ?></button>
                </div>
                <div class="phs-btn-row">
                  <a id="phsManifestRawLink" class="phs-btn" href="<?php echo $gate_manifest ? '#' : esc_url($m['manifest_url']); ?>" target="_blank" rel="noopener"><?php esc_html_e('View Raw manifest.json', 'project-hub-suite'); ?></a>
                </div>
              </div>

              <div class="phs-card">
                <h2><?php esc_html_e('Latest Release Notes', 'project-hub-suite'); ?></h2>
                <div id="phsReleaseNotes" class="phs-notes"><?php esc_html_e('Loading release notes…', 'project-hub-suite'); ?></div>
              </div>
            </div>

            <div class="phs-card">
              <h2><?php esc_html_e('Available Patches & Release History', 'project-hub-suite'); ?></h2>
              <div style="overflow-x:auto;">
                <table class="phs-table">
                  <thead>
                    <tr>
                      <th>Version</th>
                      <th>Type</th>
                      <th>Size</th>
                      <th>Notes</th>
                      <th>SHA-256 &amp; Download</th>
                    </tr>
                  </thead>
                  <tbody id="phsPatchTbody">
                    <tr><td colspan="5" style="color:var(--phs-muted);">Loading patches&hellip;</td></tr>
                  </tbody>
                </table>
              </div>
            </div>
            </div>
            <?php endif; ?>
          </div>
          <?php endif; ?>

          <!-- TAB 2B: HELP & DOCUMENTATION -->
          <?php if ($has_help_md): ?>
          <div class="phs-pane" data-phs-pane="help">
            <?php if ($m['docs_url'] !== ''): ?>
              <div class="phs-card" style="margin-bottom:18px; flex-direction:row; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                <div>
                  <h2 style="margin-bottom:2px;"><?php esc_html_e('External Documentation', 'project-hub-suite'); ?></h2>
                  <p class="phs-sub" style="margin:0;"><?php esc_html_e('View full online documentation and guides.', 'project-hub-suite'); ?></p>
                </div>
                <a class="phs-btn phs-btn-accent" href="<?php echo esc_url($m['docs_url']); ?>" target="_blank" rel="noopener"><?php esc_html_e('Open Documentation', 'project-hub-suite'); ?> &nearr;</a>
              </div>
            <?php endif; ?>
            <div class="phs-card phs-markdown-body">
              <h2><?php esc_html_e('Help & Guide', 'project-hub-suite'); ?></h2>
              <?php echo self::render_markdown($m['help_md']); ?>
            </div>
          </div>
          <?php endif; ?>

          <!-- TAB 3: ISSUE TRACKER & FEATURE REQUESTS -->
          <div class="phs-pane" data-phs-pane="tracker">
            <div class="phs-grid-2">
              <div class="phs-card">
                <h2><?php esc_html_e('Report a Bug or Request a Feature', 'project-hub-suite'); ?></h2>
                <form id="phsTrackerForm">
                  <input type="text" id="phsWebsiteHp" style="display:none;" tabindex="-1" autocomplete="off" />

                  <label class="phs-label" for="phsItemType"><?php esc_html_e('Submission Type', 'project-hub-suite'); ?></label>
                  <select id="phsItemType">
                    <option value="bug"><?php esc_html_e('Bug Report / Issue', 'project-hub-suite'); ?></option>
                    <option value="feature" selected><?php esc_html_e('Feature Request', 'project-hub-suite'); ?></option>
                  </select>

                  <label class="phs-label" for="phsItemTitle"><?php esc_html_e('Title', 'project-hub-suite'); ?></label>
                  <input id="phsItemTitle" type="text" maxlength="120" required placeholder="Concise summary of the bug or feature..." />

                  <div class="phs-grid-2" style="gap:10px; margin-bottom:0;">
                    <div>
                      <label class="phs-label" for="phsItemCategory"><?php esc_html_e('Category', 'project-hub-suite'); ?></label>
                      <input id="phsItemCategory" type="text" maxlength="48" value="General" />
                    </div>
                    <div>
                      <label class="phs-label" for="phsItemPriority"><?php esc_html_e('Priority', 'project-hub-suite'); ?></label>
                      <select id="phsItemPriority">
                        <option value="Low">Low</option>
                        <option value="Normal" selected>Normal</option>
                        <option value="High">High</option>
                        <option value="Critical">Critical</option>
                      </select>
                    </div>
                  </div>

                  <label class="phs-label" for="phsItemDesc"><?php esc_html_e('Details / Steps to Reproduce', 'project-hub-suite'); ?></label>
                  <textarea id="phsItemDesc" maxlength="1200" required placeholder="Describe the issue or requested feature..."></textarea>

                  <label class="phs-check">
                    <input id="phsItemAnon" type="checkbox" />
                    <span><?php esc_html_e('Submit anonymously', 'project-hub-suite'); ?></span>
                  </label>

                  <div id="phsItemAuthorWrap">
                    <label class="phs-label" for="phsItemAuthor"><?php esc_html_e('Your Name / Handle', 'project-hub-suite'); ?></label>
                    <input id="phsItemAuthor" type="text" maxlength="48" placeholder="Optional display name" />
                  </div>

                  <div id="phsTrackerBanner" class="phs-banner"></div>
                  <button type="submit" class="phs-btn phs-btn-primary" style="margin-top:12px;"><?php esc_html_e('Submit to Tracker', 'project-hub-suite'); ?></button>
                </form>
              </div>

              <div class="phs-card">
                <h2><?php esc_html_e('Tracker Summary', 'project-hub-suite'); ?></h2>
                <div class="phs-stats-mini">
                  <div class="phs-stat"><div class="val" id="phsStatBugs">0</div><div class="lbl"><?php esc_html_e('Bug Reports', 'project-hub-suite'); ?></div></div>
                  <div class="phs-stat"><div class="val" id="phsStatFeats">0</div><div class="lbl"><?php esc_html_e('Feature Requests', 'project-hub-suite'); ?></div></div>
                </div>
                <p class="phs-sub" style="margin-top:14px;">
                  <?php esc_html_e('Upvote any bug or feature below, or click "Sponsor" to back a specific bug fix or feature request with a PayPal contribution.', 'project-hub-suite'); ?>
                </p>
                <div class="phs-filter-row">
                  <button type="button" class="phs-preset-btn active" data-phs-filter="all"><?php esc_html_e('All', 'project-hub-suite'); ?></button>
                  <button type="button" class="phs-preset-btn" data-phs-filter="bug"><?php esc_html_e('Bugs / Issues', 'project-hub-suite'); ?></button>
                  <button type="button" class="phs-preset-btn" data-phs-filter="feature"><?php esc_html_e('Feature Requests', 'project-hub-suite'); ?></button>
                </div>
              </div>
            </div>

            <div class="phs-card">
              <h2><?php esc_html_e('Issues & Feature Requests Board', 'project-hub-suite'); ?></h2>
              <div id="phsTrackerList" class="phs-tracker-list">
                <div style="color:var(--phs-muted);">Loading tracker items&hellip;</div>
              </div>
            </div>
          </div>

          <!-- TAB 4: DONATE & PER-PROJECT GOAL TRACKER -->
          <div class="phs-pane" data-phs-pane="donate">
            <div class="phs-stats-row">
              <div class="phs-stat"><div class="val phs-js-raised">$0.00</div><div class="lbl"><?php printf(esc_html__('Raised for %s (%s)', 'project-hub-suite'), esc_html($title), esc_html($currency)); ?></div></div>
              <div class="phs-stat"><div class="val" id="phsStatDonations">0</div><div class="lbl"><?php esc_html_e('Verified Donations', 'project-hub-suite'); ?></div></div>
              <?php if ($m['donation_goal'] > 0): ?>
                <div class="phs-stat"><div class="val"><span class="phs-js-pct">0</span>%</div><div class="lbl"><?php printf(esc_html__('Of %s Goal', 'project-hub-suite'), esc_html(number_format($m['donation_goal'], 2) . ' ' . $currency)); ?></div></div>
              <?php endif; ?>
            </div>

            <?php if ($m['donation_goal'] > 0): ?>
              <div class="phs-goal-banner">
                <div class="phs-goal-head">
                  <strong><?php esc_html_e('Funding Goal Progress', 'project-hub-suite'); ?></strong>
                  <span><strong class="phs-js-raised">$0.00</strong> / <?php echo esc_html(number_format($m['donation_goal'], 2) . ' ' . $currency); ?></span>
                </div>
                <div class="phs-progress-track"><div class="phs-progress-fill phs-js-bar" style="width:0%;"></div></div>
              </div>
            <?php endif; ?>

            <div class="phs-grid-2">
              <div class="phs-card">
                <h2><?php esc_html_e('Donate or Sponsor via PayPal', 'project-hub-suite'); ?></h2>
                <p class="phs-sub"><?php esc_html_e('Fund general project development, place a bounty on a bug fix, or sponsor a feature request. Public or anonymous.', 'project-hub-suite'); ?></p>

                <div class="phs-preset-row">
                  <button type="button" class="phs-preset-btn" data-amt="5">$5</button>
                  <button type="button" class="phs-preset-btn active" data-amt="10">$10</button>
                  <button type="button" class="phs-preset-btn" data-amt="25">$25</button>
                  <button type="button" class="phs-preset-btn" data-amt="50">$50</button>
                  <button type="button" class="phs-preset-btn" data-amt="100">$100</button>
                </div>

                <label class="phs-label" for="phsDonateAmount"><?php printf(esc_html__('Amount (%s)', 'project-hub-suite'), esc_html($currency)); ?></label>
                <input id="phsDonateAmount" type="number" min="1" max="10000" step="0.01" value="10.00" />

                <label class="phs-label" for="phsDonateType"><?php esc_html_e('Contribution Purpose', 'project-hub-suite'); ?></label>
                <select id="phsDonateType">
                  <option value="general"><?php esc_html_e('Basic Donation to This Project', 'project-hub-suite'); ?></option>
                  <option value="bug_fix"><?php esc_html_e('Sponsor a Bug Fix (Issue Bounty)', 'project-hub-suite'); ?></option>
                  <option value="feature"><?php esc_html_e('Sponsor a Feature Request', 'project-hub-suite'); ?></option>
                </select>

                <div id="phsTargetItemWrap" style="display:none;">
                  <label class="phs-label" for="phsDonateTargetItem"><?php esc_html_e('Select Bug / Feature to Sponsor', 'project-hub-suite'); ?></label>
                  <select id="phsDonateTargetItem">
                    <option value="">&mdash; Choose an item &mdash;</option>
                  </select>
                </div>

                <label class="phs-check">
                  <input id="phsDonateAnon" type="checkbox" />
                  <span><strong><?php esc_html_e('Remain Anonymous', 'project-hub-suite'); ?></strong> &mdash; <?php esc_html_e('display as "Anonymous" everywhere', 'project-hub-suite'); ?></span>
                </label>

                <div id="phsDonorNameWrap">
                  <label class="phs-label" for="phsDonorName"><?php esc_html_e('Public Display Name', 'project-hub-suite'); ?></label>
                  <input id="phsDonorName" type="text" maxlength="48" placeholder="Your name, studio, or handle" />
                </div>

                <label class="phs-label" for="phsDonorMsg"><?php esc_html_e('Optional Public Note', 'project-hub-suite'); ?></label>
                <input id="phsDonorMsg" type="text" maxlength="240" placeholder="Optional shoutout shown in recent supporters" />

                <div id="phsDonateBanner" class="phs-banner"></div>

                <?php if (!$paypal_ready): ?>
                  <div class="phs-banner phs-warn show">
                    <strong>PayPal Setup Required:</strong> Configure PayPal Client ID &amp; Secret under <code>Project Hub &rarr; PayPal Settings</code> in WP Admin.
                  </div>
                <?php else: ?>
                  <div id="phsPaypalButtons" style="margin-top:16px;"></div>
                  <?php if ($paypal_env === 'sandbox'): ?>
                    <div style="font-size:0.78rem; color:var(--phs-amber); text-align:center; margin-top:6px;">PayPal Sandbox Mode Active</div>
                  <?php endif; ?>
                <?php endif; ?>
              </div>

              <div class="phs-card">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                  <h2><?php esc_html_e('Project Contributors', 'project-hub-suite'); ?></h2>
                  <label style="font-size:0.82rem; color:var(--phs-muted); cursor:pointer;">
                    <input id="phsShowAnonChart" type="checkbox" checked /> <?php esc_html_e('Include Anonymous', 'project-hub-suite'); ?>
                  </label>
                </div>
                <div class="phs-chart-wrap"><canvas id="phsContribChart"></canvas></div>
                <table class="phs-table">
                  <thead><tr><th>#</th><th>Contributor</th><th>Count</th><th>Total</th></tr></thead>
                  <tbody id="phsContribTbody">
                    <tr><td colspan="4" style="color:var(--phs-muted);">No contributions yet.</td></tr>
                  </tbody>
                </table>
              </div>
            </div>

            <div class="phs-card">
              <h2><?php esc_html_e('Recent Project Supporters', 'project-hub-suite'); ?></h2>
              <div id="phsRecentFeed" class="phs-feed-list">
                <div style="color:var(--phs-muted);">No donations recorded yet.</div>
              </div>
            </div>
          </div>

        </div>
        <?php
        self::$rendering_portal = false;
        return (string) ob_get_clean();
    }
}
