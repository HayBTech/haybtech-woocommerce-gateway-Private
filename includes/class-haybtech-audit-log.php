<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Security audit trail (custom table).
 *
 * Captures:
 *   - settings_changed       (admin updated keys/secrets)
 *   - webhook_signature_fail (HMAC rejected)
 *   - webhook_rate_limited   (IP throttled)
 *   - webhook_processed      (handled event)
 *   - refund_attempted       (admin or auto)
 *   - refund_succeeded
 *   - refund_failed
 *   - payment_initiated
 *   - payment_failed
 *
 * Retained for 90 days, pruned by daily cron.
 */
final class HayBTech_Audit_Log {

    const TABLE         = 'haybtech_audit_log';
    const RETENTION_DAY = 90;

    public static function table_name() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    public static function create_table_sql() {
        global $wpdb;
        $table   = self::table_name();
        $charset = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            event VARCHAR(64) NOT NULL,
            order_id BIGINT UNSIGNED NULL,
            user_id BIGINT UNSIGNED NULL,
            ip VARCHAR(45) NULL,
            user_agent VARCHAR(255) NULL,
            context LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY event (event),
            KEY order_id (order_id),
            KEY created_at (created_at)
        ) {$charset};";
    }

    /**
     * Record an event. context is JSON-encoded with secret keys redacted.
     *
     * @param string $event
     * @param array  $context
     * @param int|null $order_id
     */
    public static function record($event, array $context = [], $order_id = null) {
        global $wpdb;

        $context = self::redact($context);
        $json    = wp_json_encode($context);
        if ($json === false) {
            $json = '{}';
        }

        $wpdb->insert(
            self::table_name(),
            [
                'event'      => substr((string) $event, 0, 64),
                'order_id'   => $order_id ? (int) $order_id : null,
                'user_id'    => function_exists('get_current_user_id') ? (int) get_current_user_id() : null,
                'ip'         => substr((string) HayBTech_Rate_Limiter::client_ip(), 0, 45),
                'user_agent' => isset($_SERVER['HTTP_USER_AGENT']) ? substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 255) : null,
                'context'    => $json,
                'created_at' => current_time('mysql', true),
            ],
            ['%s', '%d', '%d', '%s', '%s', '%s', '%s']
        );

        // Mirror to WC logger for ops visibility.
        if (class_exists('WC_Logger') && function_exists('wc_get_logger')) {
            wc_get_logger()->info('[audit] ' . $event . ' ' . $json, ['source' => 'haybtech-gateway']);
        }
    }

    /**
     * Redact known sensitive keys from logged context.
     */
    private static function redact(array $context) {
        $sensitive = ['secret', 'password', 'token', 'key', 'pin', 'cvv', 'webhook_secret', 'secret_key'];
        array_walk_recursive($context, function (&$value, $key) use ($sensitive) {
            $needle = strtolower((string) $key);
            foreach ($sensitive as $s) {
                if (strpos($needle, $s) !== false) {
                    $value = '********';
                    return;
                }
            }
        });
        return $context;
    }

    public static function prune() {
        global $wpdb;
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::RETENTION_DAY * DAY_IN_SECONDS);
        $wpdb->query($wpdb->prepare(
            "DELETE FROM " . self::table_name() . " WHERE created_at < %s",
            $cutoff
        ));
    }
}
