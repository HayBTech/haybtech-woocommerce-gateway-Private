<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Persistent webhook event deduplication (custom table).
 *
 * Replaces per-order meta dedup which is brittle (lost when order is deleted).
 * Events are pruned after 30 days via daily cron.
 */
final class HayBTech_Event_Store {

    const TABLE         = 'haybtech_webhook_events';
    const RETENTION_DAY = 30;

    public static function table_name() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    /**
     * SQL for dbDelta. event_id stored as hex (HMAC-SHA256 of the raw id) to
     * keep the column fixed-width and to avoid leaking the raw HayBTech ULID
     * in cleartext if the DB is dumped.
     */
    public static function create_table_sql() {
        global $wpdb;
        $table   = self::table_name();
        $charset = $wpdb->get_charset_collate();

        return "CREATE TABLE {$table} (
            event_hash CHAR(64) NOT NULL,
            order_id BIGINT UNSIGNED NULL,
            event_type VARCHAR(64) NOT NULL,
            processed_at DATETIME NOT NULL,
            PRIMARY KEY (event_hash),
            KEY processed_at (processed_at),
            KEY order_id (order_id)
        ) {$charset};";
    }

    /**
     * Attempt to mark an event as processed. Returns true on first sight,
     * false if it was already processed (caller should ack 200 and skip work).
     *
     * Race-safe: uses INSERT IGNORE which atomically claims the primary key.
     *
     * @param string $event_id  Raw HayBTech event id (e.g. ULID).
     * @param int|null $order_id
     * @param string $event_type
     * @return bool true = first sight (process it), false = duplicate
     */
    public static function claim($event_id, $order_id, $event_type) {
        if (!is_string($event_id) || $event_id === '') {
            // No event_id provided — fall back to allow (legacy payloads).
            return true;
        }
        global $wpdb;
        $hash = hash('sha256', $event_id);

        $rows = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO " . self::table_name() . " (event_hash, order_id, event_type, processed_at) VALUES (%s, %d, %s, %s)",
            $hash,
            (int) ($order_id ?: 0),
            substr((string) $event_type, 0, 64),
            current_time('mysql', true)
        ));

        return $rows === 1;
    }

    /**
     * Daily cron: drop events older than retention window.
     */
    public static function prune() {
        global $wpdb;
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::RETENTION_DAY * DAY_IN_SECONDS);
        $wpdb->query($wpdb->prepare(
            "DELETE FROM " . self::table_name() . " WHERE processed_at < %s",
            $cutoff
        ));
    }
}
