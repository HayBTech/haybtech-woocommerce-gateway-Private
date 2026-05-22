<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Token-bucket rate limiter backed by WP transients.
 *
 * Per-IP cap on webhook endpoint protects the WC logger and audit table
 * from being flooded by bogus signatures.
 *
 * Default: 60 requests / minute / IP. Filterable.
 */
final class HayBTech_Rate_Limiter {

    /**
     * @param string $key   Unique key (e.g. "webhook:<ip>").
     * @param int    $limit Max hits in the window.
     * @param int    $window_seconds
     * @return array{allowed: bool, remaining: int, retry_after: int}
     */
    public static function hit($key, $limit = 60, $window_seconds = 60) {
        $bucket_key = 'haybtech_rl_' . md5($key);
        $now        = time();

        $bucket = get_transient($bucket_key);
        if (!is_array($bucket) || !isset($bucket['count'], $bucket['reset_at'])) {
            $bucket = ['count' => 0, 'reset_at' => $now + $window_seconds];
        }

        if ($bucket['reset_at'] <= $now) {
            $bucket = ['count' => 0, 'reset_at' => $now + $window_seconds];
        }

        $bucket['count']++;
        set_transient($bucket_key, $bucket, max(1, $bucket['reset_at'] - $now));

        $allowed = $bucket['count'] <= (int) $limit;
        return [
            'allowed'     => $allowed,
            'remaining'   => max(0, (int) $limit - $bucket['count']),
            'retry_after' => $allowed ? 0 : max(1, $bucket['reset_at'] - $now),
        ];
    }

    /**
     * Best-effort client IP. Honours common reverse proxy headers but only
     * when the request actually came from a trusted hop (REMOTE_ADDR is
     * private/localhost). Otherwise falls back to REMOTE_ADDR so X-F-F can't
     * be spoofed to bypass rate limits.
     */
    public static function client_ip() {
        $remote = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '0.0.0.0';
        $remote = filter_var($remote, FILTER_VALIDATE_IP) ?: '0.0.0.0';

        if (!self::is_trusted_hop($remote)) {
            return $remote;
        }

        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR'] as $header) {
            if (empty($_SERVER[$header])) {
                continue;
            }
            $first = trim(explode(',', (string) $_SERVER[$header])[0]);
            $ip    = filter_var($first, FILTER_VALIDATE_IP);
            if ($ip !== false) {
                return $ip;
            }
        }
        return $remote;
    }

    private static function is_trusted_hop($ip) {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) === false;
    }
}
