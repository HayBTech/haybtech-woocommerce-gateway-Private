<?php

if (!defined('ABSPATH')) {
    exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Cart/Checkout Blocks integration for HayBTech.
 *
 * Without this class, the gateway is invisible in the React-based Checkout block
 * introduced in WooCommerce 8.3+ (the legacy shortcode checkout still works).
 */
final class WC_HayBTech_Blocks_Support extends AbstractPaymentMethodType {

    protected $name = 'haybtech';

    public function initialize() {
        $this->settings = get_option('woocommerce_haybtech_settings', []);
    }

    public function is_active() {
        return !empty($this->settings['enabled']) && 'yes' === $this->settings['enabled'];
    }

    public function get_payment_method_script_handles() {
        $handle = 'wc-haybtech-blocks-integration';

        wp_register_script(
            $handle,
            plugins_url('assets/js/blocks.js', HAYBTECH_GATEWAY_FILE),
            ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n'],
            HAYBTECH_GATEWAY_VERSION,
            true
        );

        if (function_exists('wp_set_script_translations')) {
            wp_set_script_translations($handle, 'haybtech-gateway');
        }

        return [$handle];
    }

    public function get_payment_method_data() {
        $base = plugins_url('assets/images/', HAYBTECH_GATEWAY_FILE);

        return [
            'title'       => $this->settings['title'] ?? __('Mobile Money', 'haybtech-gateway'),
            'description' => $this->settings['description'] ?? '',
            'supports'    => ['products', 'refunds'],
            // Classic-checkout icon (single HTML string). The Block checkout
            // uses the `icons` array below and ignores this one.
            'icon'        => apply_filters('woocommerce_haybtech_icon', ''),
            // Block checkout consumes this in assets/js/blocks.js to render
            // the three operator chips next to the payment method label.
            'icons'       => [
                ['src' => $base . 'wave.png',        'alt' => 'Wave'],
                ['src' => $base . 'orangemney.png',  'alt' => 'Orange Money'],
                ['src' => $base . 'yas.png',         'alt' => 'Yas'],
            ],
        ];
    }
}
