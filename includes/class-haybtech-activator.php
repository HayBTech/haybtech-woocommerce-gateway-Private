<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Plugin activation tasks:
 *   - Create custom tables (webhook events dedup, audit log)
 *   - Write .htaccess hardening rules into includes/ and assets/
 *   - Schedule daily prune cron
 *   - Migrate any existing plaintext secrets to encrypted at-rest format
 */
final class HayBTech_Activator {

    const SCHEMA_OPTION = 'haybtech_gateway_schema_version';
    const SCHEMA_VERSION = '1';

    public static function activate() {
        self::install_tables();
        self::write_htaccess_hardening();
        self::schedule_cron();
        self::migrate_secrets_to_encrypted();
    }

    public static function deactivate() {
        $hook = 'haybtech_daily_maintenance';
        $next = wp_next_scheduled($hook);
        if ($next) {
            wp_unschedule_event($next, $hook);
        }
    }

    private static function install_tables() {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $current = (string) get_option(self::SCHEMA_OPTION, '');
        if ($current === self::SCHEMA_VERSION) {
            return;
        }

        dbDelta(HayBTech_Event_Store::create_table_sql());
        dbDelta(HayBTech_Audit_Log::create_table_sql());

        update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, false);
    }

    /**
     * Writes restrictive .htaccess to plugin subfolders. Belt + suspenders:
     * core WordPress already has ABSPATH guards, but this stops PHP files
     * from being directly executed by Apache if a misconfigured site exposes
     * the plugin directory.
     */
    private static function write_htaccess_hardening() {
        $dirs = [
            HAYBTECH_GATEWAY_PATH . 'includes',
            HAYBTECH_GATEWAY_PATH . 'includes/sdk',
        ];

        $rules = "# HayBTech hardening — block direct PHP execution\n"
               . "<IfModule mod_authz_core.c>\n"
               . "    <FilesMatch \"\\.(php|phtml|inc)$\">\n"
               . "        Require all denied\n"
               . "    </FilesMatch>\n"
               . "</IfModule>\n"
               . "<IfModule !mod_authz_core.c>\n"
               . "    <FilesMatch \"\\.(php|phtml|inc)$\">\n"
               . "        Order Deny,Allow\n"
               . "        Deny from all\n"
               . "    </FilesMatch>\n"
               . "</IfModule>\n";

        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $path = trailingslashit($dir) . '.htaccess';
            // Don't overwrite if user customized it.
            if (file_exists($path) && strpos((string) file_get_contents($path), 'HayBTech hardening') === false) {
                continue;
            }
            // Use WP filesystem when available, fallback to file_put_contents.
            @file_put_contents($path, $rules, LOCK_EX);
        }
    }

    private static function schedule_cron() {
        $hook = 'haybtech_daily_maintenance';
        if (!wp_next_scheduled($hook)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', $hook);
        }
    }

    /**
     * One-shot migration of existing plaintext secrets to AES-256-GCM at rest.
     * Safe to re-run: HayBTech_Encryption::is_encrypted() guards.
     */
    private static function migrate_secrets_to_encrypted() {
        $opt = get_option('woocommerce_haybtech_settings');
        if (!is_array($opt)) {
            return;
        }
        $touched = false;
        foreach (['live_secret_key', 'test_secret_key', 'webhook_secret'] as $field) {
            if (!isset($opt[$field]) || $opt[$field] === '') {
                continue;
            }
            if (HayBTech_Encryption::is_encrypted($opt[$field])) {
                continue;
            }
            $cipher = HayBTech_Encryption::encrypt((string) $opt[$field]);
            if ($cipher !== '') {
                $opt[$field] = $cipher;
                $touched = true;
            }
        }
        if ($touched) {
            update_option('woocommerce_haybtech_settings', $opt, false /* autoload=no */);
        }
    }
}
