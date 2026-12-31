<?php
/**
 * Plugin Name:       Project Hub Suite
 * Plugin URI:        https://mce.llc
 * Description:       Create rich, dark-workstation Project Portals with structured Overview, live Update Manifest Downloads & xdelta3 Patches, per-project Bug/Issue Tracker & Feature Requests, PayPal Orders v2 Donations (General, Bug Fix Bounties, Feature Sponsorships, Anonymous or Named), per-project Funding Goals, and a full Admin Donations & Goals Status Dashboard.
 * Version:           1.5.0
 * Requires at least: 7.2
 * Requires PHP:      8.1
 * Author:            Mind Crippling Entertainment LLC
 * Author URI:        https://mce.llc
 * License:           AGPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/agpl-3.0.html
 * Text Domain:       project-hub-suite
 *
 * @package PHS
 */

if (!defined('ABSPATH')) {
    exit;
}

$phs_version_file = __DIR__ . '/version.txt';
$phs_version_val  = is_readable($phs_version_file) ? trim((string) file_get_contents($phs_version_file)) : '';
define('PHS_VERSION', $phs_version_val !== '' ? $phs_version_val : '1.2.0');
define('PHS_PLUGIN_FILE', __FILE__);
define('PHS_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('PHS_PLUGIN_URL', plugin_dir_url(__FILE__));
define('PHS_OPTION_SETTINGS', 'phs_paypal_settings');
define('PHS_CPT', 'phs_project');

require_once PHS_PLUGIN_DIR . 'includes/class-phs-database.php';
require_once PHS_PLUGIN_DIR . 'includes/class-phs-cpt.php';
require_once PHS_PLUGIN_DIR . 'includes/class-phs-paywall.php';
require_once PHS_PLUGIN_DIR . 'includes/class-phs-downloads.php';
require_once PHS_PLUGIN_DIR . 'includes/class-phs-rest-api.php';
require_once PHS_PLUGIN_DIR . 'includes/class-phs-renderer.php';
require_once PHS_PLUGIN_DIR . 'includes/class-phs-admin.php';
require_once PHS_PLUGIN_DIR . 'includes/class-phs-wizard.php';

/**
 * Retrieve PayPal & global plugin settings with safe defaults.
 */
function phs_get_settings(): array {
    $saved = get_option(PHS_OPTION_SETTINGS, []);
    if (!is_array($saved)) {
        $saved = [];
    }
    $merged = array_merge([
        'environment'             => 'sandbox',
        'client_id'               => '',
        'client_secret'           => '',
        'currency'                => 'USD',
        'min_amount'              => 1.00,
        'max_amount'              => 10000.00,
        'pay_button_label'        => 'Pay & Unlock Download',
        'pay_button_color'        => 'gold',
        'pay_button_paypal_label' => 'pay',
        'unlock_expiry_hours'     => 72,
        'webhook_id'              => '',
    ], $saved);

    if (defined('PHS_PAYPAL_CLIENT_SECRET') && is_string(PHS_PAYPAL_CLIENT_SECRET) && PHS_PAYPAL_CLIENT_SECRET !== '') {
        $merged['client_secret'] = PHS_PAYPAL_CLIENT_SECRET;
    }

    return $merged;
}

register_activation_hook(__FILE__, static function (): void {
    PHS_Database::install();
    PHS_CPT::register_post_type();
    flush_rewrite_rules();
});

register_deactivation_hook(__FILE__, static function (): void {
    flush_rewrite_rules();
});

add_action('plugins_loaded', static function (): void {
    PHS_Database::maybe_upgrade();
    PHS_CPT::init();
    PHS_Rest_Api::init();
    PHS_Downloads::init();
    PHS_Renderer::init();
    if (is_admin()) {
        PHS_Admin::init();
        PHS_Wizard::init();
    }
});
