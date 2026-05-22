<?php
/**
 * Plugin Name: HayBTech for WooCommerce
 * Plugin URI: https://haybtech.com/wordpress
 * Description: Acceptez les paiements via HayBTech sur votre boutique WooCommerce.
 * Version: 1.1.0
 * Author: HayBTech Team
 * Author URI: https://haybtech.com
 * License: MIT
 * Text Domain: haybtech-gateway
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * WC requires at least: 6.0
 * WC tested up to: 9.4
 */

if (!defined('ABSPATH')) {
    exit;
}

define('HAYBTECH_GATEWAY_VERSION', '1.1.0');
define('HAYBTECH_GATEWAY_FILE', __FILE__);
define('HAYBTECH_GATEWAY_PATH', plugin_dir_path(__FILE__));
define('HAYBTECH_GATEWAY_MIN_PHP', '7.4');

/**
 * Refuse activation on PHP < 7.4 with a friendly message.
 * Belt + suspenders: also short-circuits at every runtime if PHP is downgraded.
 */
register_activation_hook(__FILE__, 'haybtech_gateway_activation_check');
function haybtech_gateway_activation_check() {
    if (version_compare(PHP_VERSION, HAYBTECH_GATEWAY_MIN_PHP, '<')) {
        deactivate_plugins(plugin_basename(__FILE__));
        wp_die(
            sprintf(
                /* translators: 1: minimum PHP version, 2: current PHP version */
                esc_html__('HayBTech for WooCommerce requires PHP %1$s or higher. You are running PHP %2$s. Please ask your host to upgrade.', 'haybtech-gateway'),
                esc_html(HAYBTECH_GATEWAY_MIN_PHP),
                esc_html(PHP_VERSION)
            ),
            esc_html__('Plugin Activation Error', 'haybtech-gateway'),
            ['back_link' => true]
        );
    }
}

if (version_compare(PHP_VERSION, HAYBTECH_GATEWAY_MIN_PHP, '<')) {
    add_action('admin_notices', function () {
        printf(
            '<div class="notice notice-error"><p><strong>HayBTech:</strong> %s</p></div>',
            sprintf(
                /* translators: 1: minimum PHP version, 2: current PHP version */
                esc_html__('PHP %1$s+ requis. Vous êtes en PHP %2$s. Plugin désactivé.', 'haybtech-gateway'),
                esc_html(HAYBTECH_GATEWAY_MIN_PHP),
                esc_html(PHP_VERSION)
            )
        );
    });
    return;
}

/**
 * HPOS (Custom Order Tables) + Cart/Checkout Blocks compatibility.
 *
 * WooCommerce 8.2+ scans this declaration; without it the plugin shows
 * "incompatible" in WC > Settings > Advanced > Features.
 */
add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            __FILE__,
            true
        );
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'cart_checkout_blocks',
            __FILE__,
            true
        );
    }
});

add_action('plugins_loaded', 'haybtech_gateway_init', 0);

function haybtech_gateway_init() {
    load_plugin_textdomain(
        'haybtech-gateway',
        false,
        dirname(plugin_basename(__FILE__)) . '/languages'
    );

    if (!class_exists('WC_Payment_Gateway')) {
        add_action('admin_notices', function () {
            echo '<div class="notice notice-error"><p>'
                . esc_html__('HayBTech for WooCommerce requires WooCommerce to be installed and active.', 'haybtech-gateway')
                . '</p></div>';
        });
        return;
    }

    // Embedded SDK (zero external dependencies)
    require_once HAYBTECH_GATEWAY_PATH . 'includes/sdk/polyfills.php';
    require_once HAYBTECH_GATEWAY_PATH . 'includes/sdk/Exceptions/HayBTechException.php';
    require_once HAYBTECH_GATEWAY_PATH . 'includes/sdk/Exceptions/ApiException.php';
    require_once HAYBTECH_GATEWAY_PATH . 'includes/sdk/Exceptions/SignatureException.php';
    require_once HAYBTECH_GATEWAY_PATH . 'includes/sdk/HayBTechResponse.php';
    require_once HAYBTECH_GATEWAY_PATH . 'includes/sdk/Resources/Payments.php';
    require_once HAYBTECH_GATEWAY_PATH . 'includes/sdk/Resources/Refunds.php';
    require_once HAYBTECH_GATEWAY_PATH . 'includes/sdk/Resources/Webhooks.php';
    require_once HAYBTECH_GATEWAY_PATH . 'includes/sdk/HayBTechClient.php';
    require_once HAYBTECH_GATEWAY_PATH . 'includes/sdk/HayBTech.php';
    require_once HAYBTECH_GATEWAY_PATH . 'includes/sdk/Webhook.php';

    // Hardening classes (order matters: encryption is leaf, audit depends on rate-limiter)
    require_once HAYBTECH_GATEWAY_PATH . 'includes/class-haybtech-encryption.php';
    require_once HAYBTECH_GATEWAY_PATH . 'includes/class-haybtech-rate-limiter.php';
    require_once HAYBTECH_GATEWAY_PATH . 'includes/class-haybtech-event-store.php';
    require_once HAYBTECH_GATEWAY_PATH . 'includes/class-haybtech-audit-log.php';
    require_once HAYBTECH_GATEWAY_PATH . 'includes/class-haybtech-activator.php';

    require_once HAYBTECH_GATEWAY_PATH . 'includes/class-wc-haybtech-gateway.php';

    add_filter('woocommerce_payment_gateways', function ($methods) {
        $methods[] = 'WC_HayBTech_Gateway';
        return $methods;
    });

    // REST API webhook route (preferred over wc-api).
    // permission_callback is intentionally open: HMAC signature is the auth
    // mechanism. Failing in permission_callback would prevent us from logging
    // forged attempts and would return 401 before signature checking, which
    // turns the endpoint into a key-existence oracle.
    add_action('rest_api_init', function () {
        register_rest_route('haybtech/v1', '/webhook', [
            'methods'             => 'POST',
            'callback'            => ['WC_HayBTech_Gateway', 'rest_handle_webhook'],
            'permission_callback' => '__return_true',
        ]);
    });

    // Daily maintenance: prune old audit log rows + webhook event_id store.
    add_action('haybtech_daily_maintenance', function () {
        if (class_exists('HayBTech_Event_Store')) {
            HayBTech_Event_Store::prune();
        }
        if (class_exists('HayBTech_Audit_Log')) {
            HayBTech_Audit_Log::prune();
        }
    });
}

// Activation / deactivation hooks (registered at file scope, not in plugins_loaded).
register_activation_hook(__FILE__, function () {
    // Need our hardening classes loaded *before* activator can do its work.
    require_once HAYBTECH_GATEWAY_PATH . 'includes/class-haybtech-encryption.php';
    require_once HAYBTECH_GATEWAY_PATH . 'includes/class-haybtech-rate-limiter.php';
    require_once HAYBTECH_GATEWAY_PATH . 'includes/class-haybtech-event-store.php';
    require_once HAYBTECH_GATEWAY_PATH . 'includes/class-haybtech-audit-log.php';
    require_once HAYBTECH_GATEWAY_PATH . 'includes/class-haybtech-activator.php';
    HayBTech_Activator::activate();
});

register_deactivation_hook(__FILE__, function () {
    require_once HAYBTECH_GATEWAY_PATH . 'includes/class-haybtech-activator.php';
    HayBTech_Activator::deactivate();
});

/**
 * Cart/Checkout Blocks integration (WooCommerce Blocks).
 */
add_action('woocommerce_blocks_loaded', function () {
    if (!class_exists(\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class)) {
        return;
    }

    require_once HAYBTECH_GATEWAY_PATH . 'includes/class-wc-haybtech-blocks.php';

    add_action(
        'woocommerce_blocks_payment_method_type_registration',
        function (\Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry) {
            $registry->register(new WC_HayBTech_Blocks_Support());
        }
    );
});
