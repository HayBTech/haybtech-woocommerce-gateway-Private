<?php

declare(strict_types=1);

/**
 * Polyfills for PHP 8.0+ string helpers, required when running on PHP 7.4.
 *
 * The HayBTech SDK targets PHP 7.4+ (matching WooCommerce's own minimum)
 * and forward-compat through PHP 8.5. WordPress core already polyfills
 * these on its own, but the SDK is designed to be embeddable outside WP
 * (Symfony, Laravel, raw PHP) so we ship our own copy guarded by
 * function_exists() to avoid collisions.
 */

if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool {
        return $needle === '' || strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}

if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}

if (!function_exists('str_ends_with')) {
    function str_ends_with(string $haystack, string $needle): bool {
        if ($needle === '') {
            return true;
        }
        $len = strlen($needle);
        return $len <= strlen($haystack) && substr_compare($haystack, $needle, -$len) === 0;
    }
}
