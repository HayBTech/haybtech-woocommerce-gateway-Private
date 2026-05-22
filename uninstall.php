<?php
/**
 * Fires when the user clicks "Delete" on the plugin from WP Admin > Plugins.
 *
 * We DON'T delete the WooCommerce settings option here — admins who deactivate
 * to switch keys then reactivate would lose their config. We only:
 *   - drop the audit log + event_id dedup tables (PII cleanup, GDPR-friendly)
 *   - unschedule cron
 *   - leave the .htaccess files behind (harmless)
 *
 * A site admin who genuinely wants a full wipe can delete the option manually:
 *   wp option delete woocommerce_haybtech_settings
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

// Drop custom tables.
foreach (['haybtech_webhook_events', 'haybtech_audit_log'] as $table) {
    $name = $wpdb->prefix . $table;
    // Table name is hardcoded — no injection surface. Suppress wpdb warnings.
    $wpdb->query("DROP TABLE IF EXISTS `{$name}`");
}

// Schema version flag.
delete_option('haybtech_gateway_schema_version');

// Unschedule daily maintenance cron.
$hook = 'haybtech_daily_maintenance';
$next = wp_next_scheduled($hook);
while ($next) {
    wp_unschedule_event($next, $hook);
    $next = wp_next_scheduled($hook);
}

// Drop rate-limit transients (best-effort).
$wpdb->query("DELETE FROM `{$wpdb->options}` WHERE option_name LIKE '\\_transient\\_haybtech\\_rl\\_%' OR option_name LIKE '\\_transient\\_timeout\\_haybtech\\_rl\\_%'");
