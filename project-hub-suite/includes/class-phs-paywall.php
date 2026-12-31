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

        $currency = strtoupper(trim((string) ($global['currency'] ?? 'USD')));

        return [
            'enabled'             => $enabled,
            'mode'                => $mode,
            'regular_price'       => $regular_price,
            'min_price'           => $min_price,
            'sale_enabled'        => $sale_enabled,
            'sale_active'         => $sale_active,
            'sale_price'          => $sale_price,
            'sale_start'          => $sale_start,
            'sale_end'            => $sale_end,
            'sale_label'          => $sale_label !== '' ? $sale_label : __('SALE', 'project-hub-suite'),
            'effective_price'     => $effective_price,
            'effective_min_price' => $effective_min,
            'button_label'        => $btn_label,
            'paypal_color'        => (string) ($global['pay_button_color'] ?? 'gold'),
            'paypal_label'        => (string) ($global['pay_button_paypal_label'] ?? 'pay'),
            'description'         => (string) get_post_meta($project_id, '_phs_pay_description', true),
            'download_url'        => (string) get_post_meta($project_id, '_phs_pay_download_url', true),
            'download_label'      => $dl_label,
            'gate_manifest'       => $gate_manifest,
            'allow_discounts'     => $allow_discounts,
            'currency'            => $currency,
        ];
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
            if (!$row) {
                return ['ok' => false, 'error' => 'Invalid discount code.'];
            }
            if (((int) $row['is_active']) !== 1) {
                return ['ok' => false, 'error' => 'This discount code is no longer active.'];
            }
            $code_pid = (int) $row['project_id'];
            if ($code_pid > 0 && $code_pid !== $project_id) {
                return ['ok' => false, 'error' => 'This discount code is not valid for this project.'];
            }
            $max_uses   = (int) $row['max_uses'];
            $used_count = (int) $row['used_count'];
            if ($max_uses > 0 && $used_count >= $max_uses) {
                return ['ok' => false, 'error' => 'This discount code has reached its maximum number of uses.'];
            }
            if (!empty($row['expires_at'])) {
                $exp_ts = strtotime((string) $row['expires_at'] . ' UTC');
                if ($exp_ts !== false && time() > $exp_ts) {
                    return ['ok' => false, 'error' => 'This discount code has expired.'];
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
     */
    public static function build_unlock_payload(int $project_id, string $token, ?string $expires_at = null): array {
        $cfg          = self::get_config($project_id);
        $manifest_url = (string) get_post_meta($project_id, '_phs_manifest_url', true);
        $permalink    = get_permalink($project_id);

        return [
            'unlocked'       => true,
            'unlock_token'   => $token,
            'download_url'   => $cfg['download_url'],
            'download_label' => $cfg['download_label'],
            'manifest_url'   => ($cfg['gate_manifest'] && $manifest_url !== '') ? $manifest_url : '',
            'project_url'    => $permalink ? add_query_arg('tab', 'downloads', $permalink) : '',
            'expires_at'     => $expires_at ? gmdate('c', strtotime($expires_at . ' UTC') ?: time()) : null,
        ];
    }
}
