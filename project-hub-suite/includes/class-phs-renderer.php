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
        if (!$post) {
            return '';
        }
        self::$rendering_portal = true;
        $content_html = apply_filters('the_content', $post->post_content);
        return self::render_portal($pid, $content_html);
    }

    private static function enqueue_portal_assets(int $project_id, string $manifest_url): void {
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

        wp_enqueue_script('phs-portal');
        wp_localize_script('phs-portal', 'PhsPortalConfig', [
            'projectId'   => $project_id,
            'restBase'    => esc_url_raw(rest_url('project-hub/v1/')),
            'nonce'       => wp_create_nonce('wp_rest'),
            'currency'    => $currency,
            'minAmount'   => (float) ($opts['min_amount'] ?? 1.00),
            'maxAmount'   => (float) ($opts['max_amount'] ?? 10000.00),
            'manifestUrl' => $manifest_url,
        ]);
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

    public static function render_portal(int $project_id, string $editor_html = ''): string {
        self::$rendering_portal = true;

        $m            = PHS_CPT::get_project_meta($project_id);
        $opts         = phs_get_settings();
        $currency     = strtoupper(trim((string) ($opts['currency'] ?? 'USD')));
        $paypal_ready = trim((string) ($opts['client_id'] ?? '')) !== '' && trim((string) ($opts['client_id'] ?? '')) !== 'YOUR_PAYPAL_CLIENT_ID';
        $paypal_env   = (($opts['environment'] ?? 'sandbox') === 'live') ? 'live' : 'sandbox';
        $has_manifest = $m['manifest_url'] !== '';
        $capabilities = self::parse_lines($m['capabilities'], 2);
        $screenshots  = self::parse_lines($m['screenshots'], 3);
        $title        = get_the_title($project_id);

        self::enqueue_portal_assets($project_id, $m['manifest_url']);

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
              <?php if ($has_manifest): ?>
                <button type="button" class="phs-btn phs-btn-primary" data-phs-goto="downloads"><?php esc_html_e('Downloads & Releases', 'project-hub-suite'); ?> &rarr;</button>
              <?php endif; ?>
              <button type="button" class="phs-btn" data-phs-goto="tracker"><?php esc_html_e('Issues & Feature Requests', 'project-hub-suite'); ?></button>
              <button type="button" class="phs-btn phs-btn-accent" data-phs-goto="donate"><?php esc_html_e('Donate & Sponsor', 'project-hub-suite'); ?></button>
              <?php if ($m['docs_url'] !== ''): ?>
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
            <?php if ($has_manifest): ?>
              <button type="button" class="phs-tab" data-phs-tab="downloads" role="tab"><?php esc_html_e('Downloads & Patches', 'project-hub-suite'); ?></button>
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

            <?php if ($m['license_notice'] !== ''): ?>
              <div class="phs-license-box">
                <strong><?php esc_html_e('License & Compatibility Notice:', 'project-hub-suite'); ?></strong>
                <?php echo nl2br(esc_html($m['license_notice'])); ?>
              </div>
            <?php endif; ?>
          </div>

          <!-- TAB 2: DOWNLOADS & MANIFEST -->
          <?php if ($has_manifest): ?>
          <div class="phs-pane" data-phs-pane="downloads">
            <div id="phsDlError" class="phs-banner phs-err"></div>

            <div class="phs-grid-3">
              <div class="phs-card">
                <h2>Windows (64-bit)</h2>
                <div class="phs-meta">
                  <div>Version: <strong id="phsWinVer">Loading&hellip;</strong> | Channel: <strong id="phsChannel">stable</strong></div>
                  <div>Size: <strong id="phsWinSize">&mdash;</strong> | Min Base: <strong id="phsMinBase">&mdash;</strong></div>
                  <div>Released: <strong id="phsWinDate">&mdash;</strong></div>
                  <div>SHA-256: <code id="phsWinSha">&mdash;</code></div>
                </div>
                <div class="phs-btn-row">
                  <a id="phsBtnWinInst" class="phs-btn phs-btn-primary phs-disabled" href="#">Download Installer (.exe)</a>
                  <a id="phsBtnWinZip" class="phs-btn phs-disabled" href="#">Portable (.zip)</a>
                  <a id="phsBtnWinPatch" class="phs-btn phs-btn-accent phs-disabled" href="#">Latest Patch</a>
                </div>
              </div>

              <div class="phs-card">
                <h2>Linux (x64)</h2>
                <p class="phs-sub"><?php esc_html_e('Portable Linux build with cross-platform binary delta patches.', 'project-hub-suite'); ?></p>
                <div class="phs-btn-row">
                  <a id="phsBtnLinuxFull" class="phs-btn phs-btn-accent phs-disabled" href="#">Download Linux (.tar.gz)</a>
                  <a id="phsBtnLinuxPatch" class="phs-btn phs-disabled" href="#">Latest Patch</a>
                </div>
              </div>

              <div class="phs-card">
                <h2>macOS (Universal)</h2>
                <p class="phs-sub"><?php esc_html_e('Apple Silicon & Intel universal bundle with binary delta patches.', 'project-hub-suite'); ?></p>
                <div class="phs-btn-row">
                  <a id="phsBtnMacFull" class="phs-btn phs-btn-accent phs-disabled" href="#">Download macOS (.zip)</a>
                  <a id="phsBtnMacPatch" class="phs-btn phs-disabled" href="#">Latest Patch</a>
                </div>
              </div>

              <?php if ($m['companion_name'] !== '' && $m['companion_url'] !== ''): ?>
              <div class="phs-card">
                <h2><?php echo esc_html($m['companion_name']); ?></h2>
                <p class="phs-sub"><?php esc_html_e('Official companion tool / addon repository.', 'project-hub-suite'); ?></p>
                <div class="phs-btn-row">
                  <a class="phs-btn phs-btn-primary" href="<?php echo esc_url($m['companion_url']); ?>" target="_blank" rel="noopener"><?php esc_html_e('Open Companion Releases', 'project-hub-suite'); ?> &nearr;</a>
                </div>
              </div>
              <?php endif; ?>
            </div>

            <div class="phs-grid-2">
              <div class="phs-card">
                <h2><?php esc_html_e('Update Manifest URL', 'project-hub-suite'); ?></h2>
                <div class="phs-url-box">
                  <input id="phsManifestInput" type="text" readonly value="<?php echo esc_attr($m['manifest_url']); ?>" />
                  <button type="button" id="phsCopyManifest" class="phs-btn"><?php esc_html_e('Copy', 'project-hub-suite'); ?></button>
                </div>
                <div class="phs-btn-row">
                  <a class="phs-btn" href="<?php echo esc_url($m['manifest_url']); ?>" target="_blank" rel="noopener"><?php esc_html_e('View Raw manifest.json', 'project-hub-suite'); ?></a>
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
