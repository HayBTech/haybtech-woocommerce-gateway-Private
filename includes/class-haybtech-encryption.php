<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * AES-256-GCM envelope encryption for secrets at rest.
 *
 * KEK is derived from WordPress AUTH_KEY + SECURE_AUTH_KEY (set in wp-config.php).
 * Encrypted blob format: "v1:<base64_nonce>:<base64_ciphertext>:<base64_tag>"
 *
 * Why GCM: authenticated encryption — DB tampering surfaces as decrypt failure
 * instead of silently returning garbage (CBC w/o HMAC would).
 *
 * Why KEK from WP auth keys: zero new key management burden; rotation = standard
 * WP procedure of changing salts; KEK never lives in DB.
 */
final class HayBTech_Encryption {

    const CIPHER  = 'aes-256-gcm';
    const VERSION = 'v1';

    /**
     * Encrypt a plaintext string. Returns the versioned blob, or '' on failure.
     *
     * @param string $plaintext
     * @return string
     */
    public static function encrypt($plaintext) {
        if ($plaintext === '' || $plaintext === null) {
            return '';
        }
        if (!function_exists('openssl_encrypt')) {
            return ''; // openssl missing — fail closed, caller falls back to plain.
        }

        $key   = self::derive_key();
        $nonce = random_bytes(12); // 96-bit nonce is the GCM standard.
        $tag   = '';

        $cipher = openssl_encrypt(
            (string) $plaintext,
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            '', // no AAD
            16  // 128-bit tag
        );

        if ($cipher === false) {
            return '';
        }

        return self::VERSION . ':' . base64_encode($nonce) . ':' . base64_encode($cipher) . ':' . base64_encode($tag);
    }

    /**
     * Decrypt a blob. Returns plaintext, or null if the blob is invalid /
     * tampered. Plain-text inputs pass through unchanged (legacy compat).
     *
     * @param string|null $blob
     * @return string|null
     */
    public static function decrypt($blob) {
        if ($blob === null || $blob === '') {
            return '';
        }
        // Legacy plaintext (no version prefix): pass through.
        if (strncmp((string) $blob, self::VERSION . ':', strlen(self::VERSION) + 1) !== 0) {
            return (string) $blob;
        }
        if (!function_exists('openssl_decrypt')) {
            return null;
        }

        $parts = explode(':', (string) $blob, 4);
        if (count($parts) !== 4) {
            return null;
        }

        $nonce  = base64_decode($parts[1], true);
        $cipher = base64_decode($parts[2], true);
        $tag    = base64_decode($parts[3], true);

        if ($nonce === false || $cipher === false || $tag === false || strlen($nonce) !== 12 || strlen($tag) !== 16) {
            return null;
        }

        $plain = openssl_decrypt(
            $cipher,
            self::CIPHER,
            self::derive_key(),
            OPENSSL_RAW_DATA,
            $nonce,
            $tag
        );

        return $plain === false ? null : $plain;
    }

    /**
     * Whether a stored value is already encrypted with our scheme.
     *
     * @param string|null $blob
     * @return bool
     */
    public static function is_encrypted($blob) {
        return is_string($blob) && strncmp($blob, self::VERSION . ':', strlen(self::VERSION) + 1) === 0;
    }

    /**
     * Derive a 32-byte AES-256 key from WordPress auth keys.
     * Falls back to NONCE_KEY + DB_PASSWORD if auth keys are absent.
     *
     * @return string raw 32 bytes
     */
    private static function derive_key() {
        $material = '';
        foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT'] as $constant) {
            if (defined($constant)) {
                $material .= (string) constant($constant);
            }
        }
        if ($material === '' && defined('DB_PASSWORD')) {
            $material = (string) constant('DB_PASSWORD');
        }
        if ($material === '') {
            // Pathological: no salts and no DB pwd. Fall back to siteurl (still better than empty).
            $material = (string) get_option('siteurl', 'haybtech-gateway-default-kek');
        }

        // HKDF-extract approximation: SHA-256 with a fixed context label.
        return hash('sha256', 'haybtech:wc-gateway:kek:v1|' . $material, true);
    }
}
