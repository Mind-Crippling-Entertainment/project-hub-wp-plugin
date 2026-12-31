<?php
/**
 * Paywall Pricing, Sales, Discount Code Evaluation & Protected Download Unlock Engine.
 *
 * @package PHS
 */

if (!defined('ABSPATH')) {
    exit;
}

class PHS_Paywall {

    /**
     * Full per-project paywall configuration (includes secret download URL; server-side only).
     */
    public static function get_config(int $project_id): array {
        $global = phs_get_settings();

        $enabled        = ((int) get_post_meta($project_id, '_phs_pay_enabled', true)) === 1;
        $mode           = (string) get_post_meta($project_id, '_phs_pay_mode', true);
        if (!in_array($mode, ['fixed', 'pwyw'], true)) {
            $mode = 'fixed';
        }

        $regular_price  = max(0.0, round((float) get_post_meta($project_id, '_phs_pay_price', true), 2));
        $min_price      = max(0.0, round((float) get_post_meta($project_id, '_phs_pay_min_price', true), 2));

        $sale_enabled   = ((int) get_post_meta($project_id, '_phs_sale_enabled', true)) === 1;
        $sale_price_raw = get_post_meta($project_id, '_phs_sale_price', true);
        $sale_price     = $sale_price_raw !== '' ? max(0.0, round((float) $sale_price_raw, 2)) : $regular_price;
        $sale_start     = trim((string) get_post_meta($project_id, '_phs_sale_start', true));
        $sale_end       = trim((string) get_post_meta($project_id, '_phs_sale_end', true));
        $sale_label     = trim((string) get_post_meta($project_id, '_phs_sale_label', true));

        $sale_active = self::is_sale_active($sale_enabled, $regular_price, $sale_price, $sale_start, $sale_end, $mode, $min_price);

        $effective_price = $sale_active ? $sale_price : $regular_price;
        if ($mode === 'pwyw') {
            $effective_min = ($sale_active && $sale_price < $min_price) ? $sale_price : $min_price;
        } else {
            $effective_min = $effective_price;
        }

        $btn_label = trim((string) get_post_meta($project_id, '_phs_pay_button_label', true));
        if ($btn_label === '') {
            $btn_label = (string) ($global['pay_button_label'] ?? 'Pay & Unlock Download');
        }

        $dl_label = trim((string) get_post_meta($project_id, '_phs_pay_download_label', true));
        if ($dl_label === '') {
            $dl_label = __('Download Release', 'project-hub-suite');
        }

        $gate_meta = get_post_meta($project_id, '_phs_pay_gate_manifest', true);
        $gate_manifest = ($gate_meta === '') ? true : (((int) $gate_meta) === 1);

        $disc_meta = get_post_meta($project_id, '_phs_allow_discounts', true);
        $allow_discounts = ($disc_meta === '') ? true : (((int) $disc_meta) === 1);

        $dur_mode = (string) get_post_meta($project_id, '_phs_unlock_duration_mode', true);
        if (!in_array($dur_mode, ['global', 'forever', 'relative', 'fixed_date'], true)) {
            $dur_mode = 'global';
        }
        $dur_val  = max(1, (int) (get_post_meta($project_id, '_phs_unlock_duration_value', true) ?: 72));
        $dur_unit = (string) get_post_meta($project_id, '_phs_unlock_duration_unit', true);
        if (!in_array($dur_unit, ['hours', 'days', 'weeks', 'months', 'years'], true)) {
            $dur_unit = 'hours';
        }
        $dur_fixed = trim((string) get_post_meta($project_id, '_phs_unlock_expires_at', true));

        $currency = strtoupper(trim((string) ($global['currency'] ?? 'USD')));

        $cfg = [
            'enabled'               => $enabled,
            'mode'                  => $mode,
            'regular_price'         => $regular_price,
            'min_price'             => $min_price,
            'sale_enabled'          => $sale_enabled,
            'sale_active'           => $sale_active,
            'sale_price'            => $sale_price,
            'sale_start'            => $sale_start,
            'sale_end'              => $sale_end,
            'sale_label'            => $sale_label !== '' ? $sale_label : __('SALE', 'project-hub-suite'),
            'effective_price'       => $effective_price,
            'effective_min_price'   => $effective_min,
            'button_label'          => $btn_label,
            'paypal_color'          => (string) ($global['pay_button_color'] ?? 'gold'),
            'paypal_label'          => (string) ($global['pay_button_paypal_label'] ?? 'pay'),
            'description'           => (string) get_post_meta($project_id, '_phs_pay_description', true),
            'download_url'          => (string) get_post_meta($project_id, '_phs_pay_download_url', true),
            'download_label'        => $dl_label,
            'gate_manifest'         => $gate_manifest,
            'allow_discounts'       => $allow_discounts,
            'unlock_duration_mode'  => $dur_mode,
            'unlock_duration_value' => $dur_val,
            'unlock_duration_unit'  => $dur_unit,
            'unlock_expires_at'     => $dur_fixed,
            'currency'              => $currency,
        ];

        $cfg['duration_label']   = self::format_duration_label($cfg, $global);
        $cfg['is_offer_expired'] = self::is_fixed_offer_expired($cfg);

        return $cfg;
    }

    /**
     * Human-readable summary of how long unlocked download access lasts for this project.
     */
    public static function format_duration_label(array $cfg, ?array $global = null): string {
        $mode = (string) ($cfg['unlock_duration_mode'] ?? 'global');
        if ($mode === 'forever') {
            return __('Lifetime access (own forever)', 'project-hub-suite');
        }
        if ($mode === 'relative') {
            $val  = max(1, (int) ($cfg['unlock_duration_value'] ?? 72));
            $unit = (string) ($cfg['unlock_duration_unit'] ?? 'hours');
            $unit_label = $val === 1 ? rtrim($unit, 's') : $unit;
            return sprintf(__('%1$d %2$s of download access', 'project-hub-suite'), $val, $unit_label);
        }
        if ($mode === 'fixed_date' && !empty($cfg['unlock_expires_at'])) {
            $tz = function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('UTC');
            $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', (string) $cfg['unlock_expires_at'], $tz);
            if ($dt instanceof DateTimeImmutable) {
                return sprintf(__('Limited-time access until %s', 'project-hub-suite'), $dt->format('M j, Y g:i A T'));
            }
            return sprintf(__('Limited-time access until %s', 'project-hub-suite'), (string) $cfg['unlock_expires_at']);
        }

        $g = $global ?? phs_get_settings();
        $h = max(0, (int) ($g['unlock_expiry_hours'] ?? 72));
        if ($h === 0) {
            return __('Lifetime access (own forever)', 'project-hub-suite');
        }
        return sprintf(__('%d hours of download access', 'project-hub-suite'), $h);
    }

    /**
     * Check whether a fixed-date limited-time download window has already passed.
     */
    public static function is_fixed_offer_expired(array $cfg): bool {
        if (($cfg['unlock_duration_mode'] ?? 'global') !== 'fixed_date') {
            return false;
        }
        $raw = trim((string) ($cfg['unlock_expires_at'] ?? ''));
        if ($raw === '') {
            return false;
        }
        $tz = function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('UTC');
        $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $raw, $tz);
        if ($dt === false) {
            try {
                $dt = new DateTimeImmutable($raw, $tz);
            } catch (Exception $e) {
                return false;
            }
        }
        return time() >= $dt->getTimestamp();
    }

    /**
     * Compute UTC MySQL DATETIME `expires_at` (or NULL for lifetime access) for a new unlock on this project.
     */
    public static function compute_unlock_expires_at(int $project_id): ?string {
        $cfg  = self::get_config($project_id);
        $mode = (string) ($cfg['unlock_duration_mode'] ?? 'global');
        $utc  = new DateTimeZone('UTC');

        if ($mode === 'forever') {
            return null;
        }

        if ($mode === 'relative') {
            $unit = (string) ($cfg['unlock_duration_unit'] ?? 'hours');
            if (!in_array($unit, ['hours', 'days', 'weeks', 'months', 'years'], true)) {
                $unit = 'hours';
            }
            $max_map = [
                'hours'  => 876000,
                'days'   => 36500,
                'weeks'  => 5200,
                'months' => 1200,
                'years'  => 100,
            ];
            $val = min($max_map[$unit], max(1, (int) ($cfg['unlock_duration_value'] ?? 72)));
            $dt  = (new DateTimeImmutable('now', $utc))->modify("+{$val} {$unit}");
            if (!$dt instanceof DateTimeImmutable || (int) $dt->format('Y') > 9999) {
                return null;
            }
            return $dt->format('Y-m-d H:i:s');
        }

        if ($mode === 'fixed_date') {
            $raw = trim((string) ($cfg['unlock_expires_at'] ?? ''));
            if ($raw === '') {
                return null;
            }
            $tz = function_exists('wp_timezone') ? wp_timezone() : $utc;
            $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $raw, $tz);
            if ($dt === false) {
                try {
                    $dt = new DateTimeImmutable($raw, $tz);
                } catch (Exception $e) {
                    return null;
                }
            }
            return $dt->setTimezone($utc)->format('Y-m-d H:i:s');
        }

        // Default: global setting
        $global       = phs_get_settings();
        $expiry_hours = max(0, (int) ($global['unlock_expiry_hours'] ?? 72));
        return $expiry_hours > 0
            ? gmdate('Y-m-d H:i:s', time() + ($expiry_hours * HOUR_IN_SECONDS))
            : null;
    }

    /**
     * Public-safe configuration for frontend JS (NEVER includes download_url).
     */
    public static function get_public_config(int $project_id): array {
        $cfg = self::get_config($project_id);
        $has_direct = $cfg['download_url'] !== '';
        unset($cfg['download_url']);
        $cfg['has_direct_download'] = $has_direct;
        return $cfg;
    }

    /**
     * Determine whether a project's sale is currently active.
     */
    public static function is_sale_active(
        bool $sale_enabled,
        float $regular_price,
        float $sale_price,
        string $sale_start,
        string $sale_end,
        string $mode = 'fixed',
        float $min_price = 0.0
    ): bool {
        if (!$sale_enabled) {
            return false;
        }
        $has_discount = ($sale_price < $regular_price) || ($mode === 'pwyw' && $sale_price < $min_price);
        if (!$has_discount) {
            return false;
        }

        $now = time();
        $tz  = function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone('UTC');

        if ($sale_start !== '') {
            $start_dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $sale_start, $tz);
            if ($start_dt === false) {
                try {
                    $start_dt = new DateTimeImmutable($sale_start, $tz);
                } catch (Exception $e) {
                    $start_dt = false;
                }
            }
            if ($start_dt instanceof DateTimeImmutable && $now < $start_dt->getTimestamp()) {
                return false;
            }
        }
        if ($sale_end !== '') {
            $end_dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $sale_end, $tz);
            if ($end_dt === false) {
                try {
                    $end_dt = new DateTimeImmutable($sale_end, $tz);
                } catch (Exception $e) {
                    $end_dt = false;
                }
            }
            if ($end_dt instanceof DateTimeImmutable && $now > $end_dt->getTimestamp()) {
                return false;
            }
        }
        return true;
    }

    /**
     * Evaluate checkout pricing, PWYW bounds, active sales, and optional discount code.
     */
    public static function calculate_checkout(int $project_id, ?float $custom_amount = null, string $discount_code = ''): array {
        $cfg    = self::get_config($project_id);
        $global = phs_get_settings();
        $max    = max(10.0, (float) ($global['max_amount'] ?? 10000.00));

        if (!$cfg['enabled']) {
            return ['ok' => false, 'error' => 'Paywall is not enabled for this project.'];
        }
        if (!empty($cfg['is_offer_expired'])) {
            return ['ok' => false, 'error' => 'This limited-time download has ended.'];
        }

        if ($cfg['mode'] === 'pwyw') {
            $chosen = $custom_amount !== null ? round($custom_amount, 2) : $cfg['effective_price'];
            if ($chosen < $cfg['effective_min_price']) {
                return [
                    'ok'    => false,
                    'error' => sprintf('Minimum amount for this download is %.2f %s.', $cfg['effective_min_price'], $cfg['currency']),
                ];
            }
            if ($chosen > $max) {
                return [
                    'ok'    => false,
                    'error' => sprintf('Maximum amount is %.2f %s.', $max, $cfg['currency']),
                ];
            }
            $base_price = $chosen;
        } else {
            $base_price = $cfg['effective_price'];
        }

        $discount_applied = false;
        $discount_id      = null;
        $discount_norm    = '';
        $discount_type    = '';
        $discount_value   = 0.0;
        $discount_amount  = 0.0;
        $discount_label   = '';

        $raw_code = trim($discount_code);
        if ($raw_code !== '') {
            if (!$cfg['allow_discounts']) {
                return ['ok' => false, 'error' => 'Discount codes are not accepted for this download.'];
            }
            $row = PHS_Database::get_discount_code_by_code($raw_code);
            $invalid_code_err = ['ok' => false, 'error' => 'Invalid or unavailable discount code.'];
            if (!$row || ((int) $row['is_active']) !== 1) {
                return $invalid_code_err;
            }
            $code_pid = (int) $row['project_id'];
            if ($code_pid > 0 && $code_pid !== $project_id) {
                return $invalid_code_err;
            }
            $max_uses   = (int) $row['max_uses'];
            $used_count = (int) $row['used_count'];
            if ($max_uses > 0 && $used_count >= $max_uses) {
                return $invalid_code_err;
            }
            if (!empty($row['expires_at'])) {
                $exp_ts = strtotime((string) $row['expires_at'] . ' UTC');
                if ($exp_ts !== false && time() > $exp_ts) {
                    return $invalid_code_err;
                }
            }

            $discount_applied = true;
            $discount_id      = (int) $row['id'];
            $discount_norm    = (string) $row['code'];
            $discount_type    = (string) $row['discount_type'];
            $discount_value   = round((float) $row['discount_value'], 2);

            if ($discount_type === 'free') {
                $discount_amount = $base_price;
                $discount_label  = '100% OFF (Free)';
            } elseif ($discount_type === 'percent') {
                $pct             = min(100.0, max(0.0, $discount_value));
                $discount_amount = round($base_price * ($pct / 100.0), 2);
                $discount_label  = $pct >= 100.0 ? '100% OFF (Free)' : (rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.') . '% OFF');
            } else {
                $discount_amount = min($base_price, max(0.0, $discount_value));
                $discount_label  = number_format($discount_value, 2) . ' ' . $cfg['currency'] . ' OFF';
            }
        }

        $final_amount = max(0.0, round($base_price - $discount_amount, 2));

        return [
            'ok'               => true,
            'project_id'       => $project_id,
            'mode'             => $cfg['mode'],
            'regular_price'    => $cfg['regular_price'],
            'sale_active'      => $cfg['sale_active'],
            'sale_label'       => $cfg['sale_label'],
            'base_price'       => $base_price,
            'discount_applied' => $discount_applied,
            'discount_code_id' => $discount_id,
            'discount_code'    => $discount_norm,
            'discount_type'    => $discount_type,
            'discount_value'   => $discount_value,
            'discount_label'   => $discount_label,
            'discount_amount'  => $discount_amount,
            'final_amount'     => $final_amount,
            'is_free'          => $final_amount <= 0.0,
            'currency'         => $cfg['currency'],
        ];
    }

    /**
     * Build the unlocked download payload returned ONLY after verified payment or free redemption.
     * Uses short-lived HMAC-signed proxy URLs so raw file/manifest locations are never exposed.
     */
    public static function build_unlock_payload(int $project_id, string $token, ?string $expires_at = null, ?array $unlock_row = null): array {
        $cfg       = self::get_config($project_id);
        $permalink = get_permalink($project_id);

        if ($unlock_row === null) {
            $unlock_row = PHS_Database::get_valid_unlock($project_id, $token);
        }

        $links = ($unlock_row && class_exists('PHS_Downloads'))
            ? PHS_Downloads::build_links($project_id, $unlock_row, $cfg)
            : ['download_url' => '', 'manifest_url' => ''];

        return [
            'unlocked'       => true,
            'unlock_token'   => $token,
            'download_url'   => $links['download_url'],
            'download_label' => $cfg['download_label'],
            'manifest_url'   => $links['manifest_url'],
            'project_url'    => $permalink ? add_query_arg('tab', 'downloads', $permalink) : '',
            'expires_at'     => $expires_at ? gmdate('c', strtotime($expires_at . ' UTC') ?: time()) : null,
        ];
    }
}
