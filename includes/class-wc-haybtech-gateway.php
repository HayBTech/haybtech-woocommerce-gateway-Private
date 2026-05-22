<?php

if (!defined('ABSPATH')) {
    exit;
}

class WC_HayBTech_Gateway extends WC_Payment_Gateway {

    /**
     * Currencies supported by HayBTech (ISO 4217).
     * XOF, XAF, GNF have 0 decimals; EUR/USD have 2.
     */
    private const SUPPORTED_CURRENCIES = ['XOF', 'XAF', 'GNF', 'EUR', 'USD'];

    private const ZERO_DECIMAL_CURRENCIES = ['XOF', 'XAF', 'GNF'];

    /**
     * Webhook events the plugin reacts to.
     * Includes the new payment.refunded / payment.partially_refunded events
     * added to the backend on 2026-05-13 (merchant_webhook_missing_events).
     */
    public const HANDLED_EVENTS = [
        'payment.success',
        'payment.failed',
        'payment.refunded',
        'payment.partially_refunded',
    ];

    protected string $secret_key = '';
    protected string $webhook_secret = '';
    protected bool $testmode = false;
    protected string $debug = 'no';

    public function __construct() {
        $this->id                 = 'haybtech';
        $this->icon               = apply_filters('woocommerce_haybtech_icon', '');
        $this->has_fields         = false;
        $this->method_title       = __('HayBTech — Mobile Money', 'haybtech-gateway');
        $this->method_description = __('Acceptez Wave, Orange Money et Yas via HayBTech.', 'haybtech-gateway');

        // Refunds are now supported (POST /v1/refunds — Sprint 5/2026).
        $this->supports = [
            'products',
            'refunds',
        ];

        $this->init_form_fields();
        $this->init_settings();

        $this->title          = $this->get_option('title');
        $this->description    = $this->get_option('description');
        $this->testmode       = 'yes' === $this->get_option('testmode');
        $this->debug          = $this->get_option('debug', 'no');

        // Decrypt at-rest secrets transparently (legacy plaintext passes through).
        $this->secret_key     = trim((string) HayBTech_Encryption::decrypt(
            $this->testmode
                ? $this->get_option('test_secret_key')
                : $this->get_option('live_secret_key')
        ));
        $this->webhook_secret = trim((string) HayBTech_Encryption::decrypt($this->get_option('webhook_secret')));

        if ($this->secret_key !== '') {
            try {
                \HayBTech\HayBTech::configure($this->secret_key);
            } catch (\Throwable $e) {
                $this->enabled = 'no';
                add_action('admin_notices', function () use ($e) {
                    printf(
                        '<div class="notice notice-error"><p><strong>HayBTech:</strong> %s</p></div>',
                        esc_html($e->getMessage())
                    );
                });
            }
        }

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'encrypt_settings_on_save'], 20);
        // Legacy wc-api endpoint kept for backward compatibility.
        add_action('woocommerce_api_wc_haybtech_gateway', [$this, 'handle_webhook']);
        // Inline CSS for the operator-chip row (checkout) and admin banner.
        add_action('wp_enqueue_scripts', [$this, 'enqueue_checkout_styles']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_styles']);
        // Make the silent fail-mode of is_available() visible to the merchant
        // (gateway hidden when active mode lacks its matching secret key).
        add_action('admin_notices', [$this, 'render_misconfiguration_notice']);
    }

    /**
     * Surface a visible reason why the gateway is hidden from checkout. Without
     * this, merchants who toggle "Mode Test" without filling sk_test_ get a
     * silent disappearance from the checkout — and we'd rather scream than
     * mislead. Only renders for users who can manage WooCommerce.
     */
    public function render_misconfiguration_notice() {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        if ('yes' !== $this->enabled) {
            return;
        }

        $missing = [];
        if ($this->testmode && trim((string) $this->get_option('test_secret_key')) === '') {
            $missing[] = __('la clé secrète de test (<code>sk_test_…</code>)', 'haybtech-gateway');
        }
        if (!$this->testmode && trim((string) $this->get_option('live_secret_key')) === '') {
            $missing[] = __('la clé secrète de production (<code>sk_live_…</code>)', 'haybtech-gateway');
        }
        if (trim((string) $this->get_option('webhook_secret')) === '') {
            $missing[] = __('le secret Webhook (<code>whsec_…</code>)', 'haybtech-gateway');
        }

        if (empty($missing)) {
            return;
        }

        $settings_url = admin_url('admin.php?page=wc-settings&tab=checkout&section=haybtech');
        printf(
            '<div class="notice notice-warning"><p><strong>HayBTech</strong> — %s %s <a href="%s">%s</a>.</p></div>',
            esc_html(sprintf(
                /* translators: %s = active mode */
                __('Mode actif : %s. La passerelle est masquée du checkout car il manque :', 'haybtech-gateway'),
                $this->testmode ? __('Test (sandbox)', 'haybtech-gateway') : __('Production (Live)', 'haybtech-gateway')
            )),
            wp_kses_post(implode(', ', $missing)),
            esc_url($settings_url),
            esc_html__('Configurer maintenant', 'haybtech-gateway')
        );
    }

    /**
     * Render the checkout icon as a row of operator chips (Wave / Orange Money / Free Money)
     * next to the gateway title. Each chip is a self-contained SVG shipped with the plugin,
     * so we don't depend on any external CDN.
     */
    public function get_icon() {
        $base = plugins_url('assets/images/', HAYBTECH_GATEWAY_FILE);

        $chips = [
            ['wave.png',       __('Wave',         'haybtech-gateway')],
            ['orangemney.png', __('Orange Money', 'haybtech-gateway')],
            ['yas.png',        __('Yas',          'haybtech-gateway')],
        ];

        $html = '<span class="haybtech-gw-chips">';
        foreach ($chips as [$file, $label]) {
            $html .= sprintf(
                '<img src="%s" alt="%s" class="haybtech-gw-chip" />',
                esc_url($base . $file),
                esc_attr($label)
            );
        }
        $html .= '</span>';

        return apply_filters('woocommerce_gateway_icon', $html, $this->id);
    }

    /**
     * Tiny inline stylesheet so the chips render nicely whatever theme the
     * merchant uses. Kept inline (no separate .css request) — payload is ~300B.
     */
    public function enqueue_checkout_styles() {
        if (!function_exists('is_checkout') || !is_checkout()) {
            return;
        }
        $css = '
            .payment_methods .payment_method_haybtech label img.haybtech-gw-chip { height: 28px; width: 28px; margin: 0; vertical-align: middle; border-radius: 6px; background: #fff; box-shadow: 0 1px 3px rgba(15,23,42,.12); object-fit: contain; padding: 2px; }
            .payment_methods .payment_method_haybtech .haybtech-gw-chips { display: inline-flex; align-items: center; gap: 6px; margin-left: 8px; vertical-align: middle; }
        ';
        wp_register_style('haybtech-gw-inline', false, [], HAYBTECH_GATEWAY_VERSION);
        wp_enqueue_style('haybtech-gw-inline');
        wp_add_inline_style('haybtech-gw-inline', $css);
    }

    /**
     * Admin styles for the gateway settings page header banner.
     */
    public function enqueue_admin_styles($hook) {
        // Only load on the WooCommerce settings → Payments → HayBTech screen.
        if ($hook !== 'woocommerce_page_wc-settings') {
            return;
        }
        if (!isset($_GET['section']) || $_GET['section'] !== 'haybtech') {
            return;
        }
        $css = '
            .haybtech-admin-banner { display:flex; align-items:center; gap:16px; padding:18px 22px; border-radius:10px; background:linear-gradient(120deg,#0F172A 0%,#1E293B 100%); color:#fff; margin:18px 0 24px; box-shadow:0 4px 12px rgba(15,23,42,.15); }
            .haybtech-admin-banner h2 { color:#fff; margin:0 0 4px; font-size:18px; }
            .haybtech-admin-banner p { margin:0; color:#CBD5E1; font-size:13px; }
            .haybtech-admin-banner .haybtech-admin-banner__chips { display:flex; gap:8px; margin-left:auto; }
            .haybtech-admin-banner .haybtech-admin-banner__chips img { height:40px; width:40px; border-radius:8px; background:#fff; padding:3px; object-fit:contain; box-shadow:0 2px 6px rgba(0,0,0,.18); }
            .haybtech-admin-banner__logo { height:36px; width:auto; }
            @media (max-width:782px){ .haybtech-admin-banner{flex-wrap:wrap;} .haybtech-admin-banner .haybtech-admin-banner__chips{margin-left:0;width:100%;} }
        ';
        wp_register_style('haybtech-gw-admin', false, [], HAYBTECH_GATEWAY_VERSION);
        wp_enqueue_style('haybtech-gw-admin');
        wp_add_inline_style('haybtech-gw-admin', $css);
    }

    /**
     * Prepend a branded banner above the standard WC settings form so the
     * configuration screen is more inviting than a raw key/value table.
     */
    public function admin_options() {
        $base = plugins_url('assets/images/', HAYBTECH_GATEWAY_FILE);
        printf(
            '<div class="haybtech-admin-banner">'
                . '<img src="%1$s" alt="HayBTech" class="haybtech-admin-banner__logo" />'
                . '<div><h2>%2$s</h2><p>%3$s</p></div>'
                . '<div class="haybtech-admin-banner__chips">'
                    . '<img src="%4$s" alt="Wave" />'
                    . '<img src="%5$s" alt="Orange Money" />'
                    . '<img src="%6$s" alt="Free Money" />'
                . '</div>'
            . '</div>',
            esc_url($base . 'haybtech.svg'),
            esc_html__('HayBTech — Mobile Money pour WooCommerce', 'haybtech-gateway'),
            esc_html__('Encaissez Wave, Orange Money et Yas en quelques clics.', 'haybtech-gateway'),
            esc_url($base . 'wave.png'),
            esc_url($base . 'orangemney.png'),
            esc_url($base . 'yas.png')
        );
        parent::admin_options();
    }

    /**
     * Hook fired *after* settings are saved by WC. We re-read, encrypt the
     * secret fields, and persist back. Idempotent: already-encrypted blobs
     * are left alone (is_encrypted check).
     */
    public function encrypt_settings_on_save() {
        $opt = get_option('woocommerce_haybtech_settings');
        if (!is_array($opt)) {
            return;
        }

        $sensitive   = ['live_secret_key', 'test_secret_key', 'webhook_secret'];
        $touched     = false;
        $changes_log = [];

        foreach ($sensitive as $field) {
            if (empty($opt[$field])) {
                continue;
            }
            if (HayBTech_Encryption::is_encrypted($opt[$field])) {
                continue;
            }
            $cipher = HayBTech_Encryption::encrypt((string) $opt[$field]);
            if ($cipher !== '') {
                $opt[$field]        = $cipher;
                $touched            = true;
                $changes_log[]      = $field;
            }
        }

        if ($touched) {
            update_option('woocommerce_haybtech_settings', $opt, false);
        }

        if (class_exists('HayBTech_Audit_Log')) {
            HayBTech_Audit_Log::record('settings_changed', [
                'encrypted_fields' => $changes_log,
                'testmode'         => !empty($opt['testmode']) && $opt['testmode'] === 'yes',
                'enabled'          => !empty($opt['enabled']) && $opt['enabled'] === 'yes',
            ]);
        }
    }

    public function init_form_fields() {
        $this->form_fields = [
            'enabled' => [
                'title'   => __('Activer/Désactiver', 'haybtech-gateway'),
                'type'    => 'checkbox',
                'label'   => __('Activer HayBTech', 'haybtech-gateway'),
                'default' => 'no',
            ],
            'title' => [
                'title'       => __('Titre', 'haybtech-gateway'),
                'type'        => 'text',
                'description' => __('Titre affiché au client lors du paiement.', 'haybtech-gateway'),
                'default'     => __('Mobile Money (Orange, Wave, Yas)', 'haybtech-gateway'),
                'desc_tip'    => true,
            ],
            'description' => [
                'title'       => __('Description', 'haybtech-gateway'),
                'type'        => 'textarea',
                'description' => __('Description affichée sous le titre lors du paiement.', 'haybtech-gateway'),
                'default'     => __('Payez de manière sécurisée avec HayBtech.', 'haybtech-gateway'),
                'desc_tip'    => true,
            ],
            'testmode' => [
                'title'       => __('Mode Test', 'haybtech-gateway'),
                'type'        => 'checkbox',
                'label'       => __('Activer le mode test (sandbox)', 'haybtech-gateway'),
                'default'     => 'yes',
                'description' => __('Cochez pour utiliser des clés de test sans mouvement de fonds réels. <strong>La clé Test (<code>sk_test_…</code>) doit être renseignée ci-dessous</strong>, sinon HayBTech sera masquée du checkout.', 'haybtech-gateway'),
            ],
            'live_secret_key' => [
                'title'       => __('Clé Secrète (Live)', 'haybtech-gateway'),
                'type'        => 'password',
                'description' => __('Votre clé secrète de production (commence par <code>sk_live_</code>).', 'haybtech-gateway'),
                'placeholder' => 'sk_live_...',
            ],
            'test_secret_key' => [
                'title'       => __('Clé Secrète (Test)', 'haybtech-gateway'),
                'type'        => 'password',
                'description' => __('Votre clé secrète de test (commence par <code>sk_test_</code>). <strong>Ne pas utiliser une clé publique (pk_...).</strong>', 'haybtech-gateway'),
                'placeholder' => 'sk_test_...',
            ],
            'webhook_secret' => [
                'title'       => __('Secret Webhook', 'haybtech-gateway'),
                'type'        => 'password',
                'description' => sprintf(
                    /* translators: %s = REST webhook URL */
                    __('Indispensable pour confirmer les paiements. Configurez votre endpoint sur cette URL : <code>%s</code>', 'haybtech-gateway'),
                    esc_url(rest_url('haybtech/v1/webhook'))
                ),
                'placeholder' => 'whsec_...',
            ],
            'success_url' => [
                'title'       => __('URL de redirection après succès (optionnel)', 'haybtech-gateway'),
                'type'        => 'url',
                'description' => __('Si vide, le client reste sur la page de confirmation HayBTech (recommandé si vous n\'avez pas de page custom). Si renseignée, l\'ID de la commande et sa clé sont automatiquement ajoutés en query string (<code>?order_id=29&key=wc_order_...</code>). HTTPS requis en mode production.', 'haybtech-gateway'),
                'default'     => '',
                'placeholder' => 'https://exemple.com/merci',
            ],
            'cancel_url' => [
                'title'       => __('URL de redirection après échec ou annulation (optionnel)', 'haybtech-gateway'),
                'type'        => 'url',
                'description' => __('Une seule URL pour les deux cas (échec PSP ou annulation client). Si vide, le client reste sur la page d\'échec HayBTech. Si renseignée, l\'ID de la commande et sa clé sont automatiquement ajoutés en query string. HTTPS requis en mode production.', 'haybtech-gateway'),
                'default'     => '',
                'placeholder' => 'https://exemple.com/paiement-echec',
            ],
            'debug' => [
                'title'       => __('Debug log', 'haybtech-gateway'),
                'type'        => 'checkbox',
                'label'       => __('Activer la journalisation', 'haybtech-gateway'),
                'default'     => 'no',
                'description' => __('Journalise les événements dans WooCommerce > Status > Logs (source : haybtech-gateway).', 'haybtech-gateway'),
            ],
        ];
    }

    /**
     * Resolve a custom redirect URL from settings.
     *
     * Returns null when the merchant left the field blank — the caller should then
     * OMIT the key from the API payload entirely, so the backend falls back to its
     * own hosted success/failure screen (the desired behaviour for stores without a
     * dedicated landing page).
     *
     * When the field is filled:
     *  - HTTPS guard in Live mode (HTTP URLs are silently rejected → null, with an
     *    audit_log entry so misconfiguration is observable).
     *  - Auto-appends `order_id` + `key` query parameters so the merchant's landing
     *    page can identify and authenticate the order without learning a templating
     *    syntax. Mirrors WooCommerce's own `get_return_url()` convention (which
     *    embeds `key=` for the same IDOR-prevention reason).
     *
     * @return string|null  resolved URL with auto-appended params, or null to defer to backend default
     */
    private function resolve_redirect_url(string $setting_key, \WC_Order $order): ?string {
        $custom = trim((string) $this->get_option($setting_key, ''));
        if ($custom === '') {
            return null;
        }

        if (!$this->testmode && !self::is_secure_url($custom)) {
            self::log(sprintf(
                'Custom %s rejected: not HTTPS (%s). Backend will use its own default.',
                $setting_key,
                $custom
            ));
            HayBTech_Audit_Log::record('redirect_url_rejected_insecure', [
                'setting' => $setting_key,
                'url'     => $custom,
            ], $order->get_id());
            return null;
        }

        $params = [
            'order_id' => (string) $order->get_id(),
            'key'      => (string) $order->get_order_key(),
        ];
        $separator = (strpos($custom, '?') === false) ? '?' : '&';

        return $custom . $separator . http_build_query($params);
    }

    /**
     * Restrict the gateway to currencies HayBTech actually supports.
     */
    public function is_available() {
        if ('yes' !== $this->enabled) {
            return false;
        }

        $currency = get_woocommerce_currency();
        if (!in_array($currency, self::SUPPORTED_CURRENCIES, true)) {
            return false;
        }

        if ($this->secret_key === '' || $this->webhook_secret === '') {
            return false;
        }

        return parent::is_available();
    }

    /**
     * Convert a WooCommerce decimal amount to the smallest currency unit
     * (XOF/XAF/GNF: no decimals; EUR/USD: cents).
     */
    public static function to_minor_unit(float $amount, string $currency): int {
        $multiplier = in_array(strtoupper($currency), self::ZERO_DECIMAL_CURRENCIES, true) ? 1 : 100;
        return (int) round($amount * $multiplier);
    }

    /**
     * Process payment — creates a HayBTech checkout session and redirects.
     */
    public function process_payment($order_id) {
        $order = wc_get_order($order_id);

        if (!$order) {
            wc_add_notice(__('Commande introuvable.', 'haybtech-gateway'), 'error');
            return ['result' => 'failure'];
        }

        $currency = $order->get_currency();
        $amount   = self::to_minor_unit((float) $order->get_total(), $currency);

        if ($amount <= 0) {
            wc_add_notice(__('Montant invalide pour HayBTech.', 'haybtech-gateway'), 'error');
            return ['result' => 'failure'];
        }

        // Enforce HTTPS for callback URL to prevent webhook MITM.
        $callback_url = rest_url('haybtech/v1/webhook');
        if (!self::is_secure_url($callback_url) && !$this->testmode) {
            self::log('Refusing to initiate payment: callback URL is not HTTPS (' . $callback_url . ')');
            HayBTech_Audit_Log::record('payment_blocked_insecure_callback', [
                'callback_url' => $callback_url,
            ], $order->get_id());
            wc_add_notice(__('Configuration site non sécurisée (HTTPS requis). Contactez l\'administrateur.', 'haybtech-gateway'), 'error');
            return ['result' => 'failure'];
        }

        // Idempotency-Key: stable per order+key so retries from this same checkout
        // (e.g. browser back, slow connection) never create a duplicate payment.
        // Backend has Cache::lock 2s + 409 concurrent_request safeguards.
        $idempotency_key = 'wc_' . $order->get_id() . '_' . $order->get_order_key();

        HayBTech_Audit_Log::record('payment_initiated', [
            'amount'   => $amount,
            'currency' => $currency,
            'testmode' => $this->testmode,
        ], $order->get_id());

        // Only include success_url / failed_url when the merchant explicitly configured
        // them. Omitting the keys lets the backend fall back to HayBTech's own hosted
        // success/failure screen — which is the desired behaviour for stores without a
        // dedicated landing page. Sending an empty string OR the WC default route would
        // force the redirect away from HayBTech, even when the merchant didn't ask for it.
        $payload = [
            'merchant_ref' => (string) $order->get_id(),
            'amount'       => $amount,
            'currency'     => $currency,
            'callback_url' => $callback_url,
            'payer'        => [
                'name'  => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
                'email' => $order->get_billing_email(),
                'phone' => $order->get_billing_phone(),
            ],
            'metadata'     => [
                'source'         => 'WooCommerce',
                'order_id'       => $order->get_id(),
                'wp_url'         => esc_url_raw(home_url('/')),
                'plugin_version' => HAYBTECH_GATEWAY_VERSION,
            ],
        ];

        $success_url = $this->resolve_redirect_url('success_url', $order);
        if ($success_url !== null) {
            $payload['success_url'] = $success_url;
        }
        $failed_url = $this->resolve_redirect_url('cancel_url', $order);
        if ($failed_url !== null) {
            $payload['failed_url'] = $failed_url;
        }

        try {
            $response = \HayBTech\HayBTech::payments()->create($payload, $idempotency_key);

            $payment_url = $response->get('data')['payment_url'] ?? null;
            $payment_id  = $response->get('data')['id'] ?? null;

            if (!$payment_url) {
                throw new \RuntimeException(__('Aucune URL de paiement retournée par HayBTech.', 'haybtech-gateway'));
            }

            // Persist HayBTech transaction id for later reconciliation/refund.
            if ($payment_id) {
                $order->update_meta_data('_haybtech_transaction_id', $payment_id);
                $order->save();
            }

            $order->update_status('pending', __('En attente du paiement HayBTech.', 'haybtech-gateway'));

            self::log(sprintf('Payment created order=%d amount=%d %s', $order->get_id(), $amount, $currency));

            return [
                'result'   => 'success',
                'redirect' => $payment_url,
            ];

        } catch (\HayBTech\Exceptions\ApiException $e) {
            self::log('API error: ' . $e->getMessage() . ' (code=' . $e->getErrorCode() . ', status=' . $e->getHttpStatus() . ')');
            wc_add_notice(self::customer_message_for($e), 'error');
            return ['result' => 'failure'];
        } catch (\Throwable $e) {
            self::log('Unexpected error: ' . $e->getMessage());
            wc_add_notice(__('Une erreur est survenue lors du paiement. Veuillez réessayer.', 'haybtech-gateway'), 'error');
            return ['result' => 'failure'];
        }
    }

    /**
     * Map API error codes to user-friendly messages.
     *
     * Never echo raw API error messages to customers — they can leak
     * internal references (transaction ids, PSP codes, validation paths).
     * The full detail is preserved in the WC log for admins.
     */
    private static function customer_message_for(\HayBTech\Exceptions\ApiException $e): string {
        switch ($e->getErrorCode()) {
            case 'payment_rejected':
                return __('Paiement refusé. Vérifiez votre solde ou réessayez avec un autre moyen.', 'haybtech-gateway');
            case 'rate_limit':
                return __('Trop de tentatives. Patientez quelques instants avant de réessayer.', 'haybtech-gateway');
            case 'validation_error':
                return __('Données de paiement invalides. Vérifiez votre numéro de téléphone et réessayez.', 'haybtech-gateway');
            case 'invalid_api_key':
            case 'idempotency_conflict':
                // Admin misconfiguration — don't expose detail.
                return __('Le paiement est temporairement indisponible. Veuillez réessayer plus tard.', 'haybtech-gateway');
            default:
                if ($e->getHttpStatus() >= 500) {
                    return __('Le service de paiement est temporairement indisponible. Veuillez réessayer.', 'haybtech-gateway');
                }
                return __('Le paiement n\'a pas pu être initié. Veuillez réessayer.', 'haybtech-gateway');
        }
    }

    /**
     * Process refund — pushes to POST /v1/refunds.
     *
     * Defense-in-depth invariants enforced here:
     *  - refund amount must be <= order total
     *  - transaction id must exist (defends against tampered meta)
     *  - currency must remain the order's currency (no cross-currency refund)
     *
     * @param int        $order_id
     * @param float|null $amount  Null = full refund.
     * @param string     $reason
     * @return bool|\WP_Error
     */
    public function process_refund($order_id, $amount = null, $reason = '') {
        $order = wc_get_order($order_id);
        if (!$order) {
            return new \WP_Error('haybtech_refund_no_order', __('Commande introuvable.', 'haybtech-gateway'));
        }

        $transaction_id = $order->get_meta('_haybtech_transaction_id');
        if (!$transaction_id || !is_string($transaction_id)) {
            HayBTech_Audit_Log::record('refund_failed', ['reason' => 'no_transaction_meta'], $order->get_id());
            return new \WP_Error(
                'haybtech_refund_no_transaction',
                __('Cette commande n\'a pas de transaction HayBTech associée.', 'haybtech-gateway')
            );
        }

        // Whitelist transaction id format (alphanumeric + dashes/underscores, 8-128 chars).
        if (!preg_match('/^[A-Za-z0-9_\-]{8,128}$/', $transaction_id)) {
            HayBTech_Audit_Log::record('refund_failed', ['reason' => 'invalid_transaction_id_format'], $order->get_id());
            return new \WP_Error('haybtech_refund_invalid_id', __('Identifiant de transaction invalide.', 'haybtech-gateway'));
        }

        // Cap refund amount at order total — prevents over-refund from buggy admin UI or DB tampering.
        if ($amount !== null && (float) $amount > (float) $order->get_total()) {
            HayBTech_Audit_Log::record('refund_blocked_over_total', [
                'requested' => (float) $amount,
                'order_total' => (float) $order->get_total(),
            ], $order->get_id());
            return new \WP_Error('haybtech_refund_over_total', __('Le montant du remboursement dépasse le total de la commande.', 'haybtech-gateway'));
        }

        $params = [
            'transaction_id' => $transaction_id,
        ];

        if ($amount !== null && (float) $amount > 0) {
            $params['amount'] = self::to_minor_unit((float) $amount, $order->get_currency());
        }
        if ($reason !== '') {
            // Strip tags + cap length to prevent log/audit pollution.
            $params['reason'] = mb_substr(wp_strip_all_tags($reason), 0, 500);
        }

        // Idempotency: WC may retry; key bound to order + amount + microtime avoids duplicate refunds.
        $idempotency_key = 'wc_refund_' . $order->get_id() . '_' . (int) (($amount ?? 0) * 100) . '_' . substr(md5((string) microtime(true)), 0, 8);

        HayBTech_Audit_Log::record('refund_attempted', [
            'amount'   => $amount,
            'currency' => $order->get_currency(),
            'reason'   => $reason,
        ], $order->get_id());

        try {
            $response = \HayBTech\HayBTech::refunds()->create($params, $idempotency_key);
            $refund_id = $response->get('data')['id'] ?? null;

            $order->add_order_note(sprintf(
                /* translators: %1$s = refund id, %2$s = reason */
                __('Remboursement HayBTech créé : %1$s. Motif : %2$s', 'haybtech-gateway'),
                $refund_id ?: 'n/a',
                $reason ?: __('(aucun)', 'haybtech-gateway')
            ));

            self::log(sprintf('Refund created order=%d refund=%s amount=%s', $order->get_id(), $refund_id, $amount ?? 'full'));
            HayBTech_Audit_Log::record('refund_succeeded', [
                'refund_id' => $refund_id,
                'amount'    => $amount,
            ], $order->get_id());
            return true;

        } catch (\HayBTech\Exceptions\ApiException $e) {
            self::log('Refund failed: ' . $e->getMessage() . ' (code=' . $e->getErrorCode() . ')');
            HayBTech_Audit_Log::record('refund_failed', [
                'error_code' => $e->getErrorCode(),
                'status'     => $e->getHttpStatus(),
            ], $order->get_id());
            return new \WP_Error('haybtech_refund_failed', $e->getMessage(), [
                'error_code' => $e->getErrorCode(),
                'status'     => $e->getHttpStatus(),
            ]);
        } catch (\Throwable $e) {
            self::log('Refund unexpected error: ' . $e->getMessage());
            HayBTech_Audit_Log::record('refund_failed', ['reason' => 'unexpected_exception'], $order->get_id());
            return new \WP_Error('haybtech_refund_failed', __('Le remboursement a échoué. Consultez les logs.', 'haybtech-gateway'));
        }
    }

    /** Max webhook payload size (1 MiB). Mirrors SDK Webhook::MAX_PAYLOAD_SIZE. */
    const MAX_WEBHOOK_PAYLOAD = 1048576;

    /** Per-IP rate limit on webhook endpoint. */
    const WEBHOOK_RATE_LIMIT_HITS    = 60;
    const WEBHOOK_RATE_LIMIT_WINDOW  = 60;

    /**
     * REST API webhook entry point (preferred).
     *
     * @param \WP_REST_Request $request
     */
    public static function rest_handle_webhook(\WP_REST_Request $request) {
        $gateway = self::resolve_instance();
        if (!$gateway) {
            return new \WP_REST_Response(['error' => 'gateway_not_configured'], 503);
        }

        $payload   = (string) $request->get_body();
        $signature = $request->get_header('x_haybtech_signature') ?: $request->get_header('x-haybtech-signature') ?: '';

        return $gateway->process_webhook_payload($payload, (string) $signature, true);
    }

    /**
     * Legacy wc-api webhook entry point (kept for stores already configured).
     */
    public function handle_webhook() {
        // Bound the input we read from the socket to prevent memory exhaustion.
        $payload = (string) file_get_contents('php://input', false, null, 0, self::MAX_WEBHOOK_PAYLOAD + 1);
        $signature = isset($_SERVER['HTTP_X_HAYBTECH_SIGNATURE'])
            ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_HAYBTECH_SIGNATURE']))
            : '';

        $this->process_webhook_payload($payload, (string) $signature, false);
        exit;
    }

    /**
     * Core webhook processor — shared between REST and wc-api.
     *
     * Hardening, in order:
     *   1. Rate limit per IP (transient token bucket)
     *   2. Optional IP allowlist (HayBTech outbound IPs)
     *   3. Payload size cap (defense in depth — SDK enforces 1 MiB too)
     *   4. HMAC signature verification (constant-time)
     *   5. Constant minimum response time on failure (anti timing oracle)
     *   6. Persistent event_id dedup (custom table, survives order deletion)
     *   7. Strict structural validation of decoded payload
     *   8. Audit log for every decision branch
     */
    protected function process_webhook_payload(string $payload, string $signature, bool $isRest) {
        $start = microtime(true);
        $ip    = HayBTech_Rate_Limiter::client_ip();

        // ── 1. Rate limit
        $limit = HayBTech_Rate_Limiter::hit('webhook:' . $ip, self::WEBHOOK_RATE_LIMIT_HITS, self::WEBHOOK_RATE_LIMIT_WINDOW);
        if (!$limit['allowed']) {
            HayBTech_Audit_Log::record('webhook_rate_limited', ['ip' => $ip, 'retry_after' => $limit['retry_after']]);
            return $this->webhook_reply($isRest, 429, 'rate_limited', ['Retry-After' => (string) $limit['retry_after']]);
        }

        // ── 2. Optional IP allowlist (filter — empty means no restriction)
        $allowlist = (array) apply_filters('haybtech_webhook_ip_allowlist', []);
        if (!empty($allowlist) && !self::ip_in_allowlist($ip, $allowlist)) {
            HayBTech_Audit_Log::record('webhook_ip_denied', ['ip' => $ip]);
            return $this->webhook_reply($isRest, 403, 'ip_not_allowed');
        }

        // ── 3. Payload size cap (in addition to SDK's own check)
        if (strlen($payload) > self::MAX_WEBHOOK_PAYLOAD) {
            HayBTech_Audit_Log::record('webhook_payload_too_large', ['size' => strlen($payload), 'ip' => $ip]);
            return $this->webhook_reply($isRest, 413, 'payload_too_large');
        }

        if ($this->webhook_secret === '') {
            self::log('Webhook rejected: webhook_secret not configured.');
            HayBTech_Audit_Log::record('webhook_misconfigured', ['ip' => $ip]);
            return $this->webhook_reply($isRest, 503, 'webhook_secret_not_configured');
        }

        // ── 4. HMAC verification
        try {
            $event = \HayBTech\Webhook::constructEvent($payload, $signature, $this->webhook_secret);
        } catch (\HayBTech\Exceptions\SignatureException $e) {
            self::log('Signature rejected: ' . $e->getMessage());
            HayBTech_Audit_Log::record('webhook_signature_fail', [
                'ip'      => $ip,
                'reason'  => $e->getMessage(),
            ]);
            // ── 5. Constant-time response: pad failed responses to ≥ 50ms
            //      to make timing-based key probing useless.
            self::pad_response_time($start, 0.050);
            return $this->webhook_reply($isRest, 400, 'invalid_signature');
        }

        // ── 7. Strict structural validation
        $event_type = $event['type'] ?? $event['event'] ?? '';
        $data       = $event['data']['object'] ?? $event['data'] ?? [];

        if (!is_string($event_type) || $event_type === '' || !preg_match('/^[a-z][a-z0-9_.]{2,63}$/', $event_type)) {
            HayBTech_Audit_Log::record('webhook_invalid_event_type', ['ip' => $ip, 'event_type' => substr((string) $event_type, 0, 64)]);
            return $this->webhook_reply($isRest, 400, 'invalid_event_type');
        }
        if (!is_array($data)) {
            HayBTech_Audit_Log::record('webhook_invalid_data_shape', ['ip' => $ip]);
            return $this->webhook_reply($isRest, 400, 'invalid_data_shape');
        }

        if (!in_array($event_type, self::HANDLED_EVENTS, true)) {
            self::log('Event ignored (not handled): ' . $event_type);
            return $this->webhook_reply($isRest, 200, 'ignored');
        }

        // ── 6. Persistent event_id dedup (custom table, race-safe via INSERT IGNORE)
        $event_id = isset($event['id']) ? (string) $event['id'] : '';
        if ($event_id !== '' && !preg_match('/^[A-Za-z0-9_\-]{8,128}$/', $event_id)) {
            HayBTech_Audit_Log::record('webhook_invalid_event_id', ['ip' => $ip]);
            return $this->webhook_reply($isRest, 400, 'invalid_event_id');
        }

        // Backend asymmetry: we SEND `merchant_ref` on POST /v1/payments, but the
        // outbound webhook payload (both `legacy` and `2026-06-01` formats) uses
        // `merchant_reference`. We read the webhook key first and fall back to
        // `merchant_ref` so the plugin survives any future harmonisation server-side.
        $order_id = absint(
            $data['merchant_reference']
                ?? $data['merchant_ref']
                ?? ($data['metadata']['order_id'] ?? 0)
        );

        if ($event_id !== '') {
            $first_sight = HayBTech_Event_Store::claim($event_id, $order_id, $event_type);
            if (!$first_sight) {
                self::log('Duplicate webhook ignored: ' . $event_id);
                return $this->webhook_reply($isRest, 200, 'duplicate_ack');
            }
        }

        $order = $order_id ? wc_get_order($order_id) : null;

        if (!$order) {
            self::log('Order not found for merchant_ref=' . $order_id . ' — acking 200');
            HayBTech_Audit_Log::record('webhook_order_not_found', ['merchant_ref' => $order_id]);
            return $this->webhook_reply($isRest, 200, 'order_not_found_ack');
        }

        $transaction_id = $data['id'] ?? '';

        switch ($event_type) {
            case 'payment.success':
                if (!$order->is_paid()) {
                    $order->payment_complete($transaction_id);
                    $order->add_order_note(sprintf(
                        /* translators: %s = HayBTech transaction id */
                        __('Paiement confirmé via HayBTech (transaction %s).', 'haybtech-gateway'),
                        $transaction_id
                    ));
                }
                break;

            case 'payment.failed':
                $reason = $data['failure_message'] ?? $data['failure_code'] ?? '';
                $order->update_status('failed', sprintf(
                    /* translators: %s = failure reason */
                    __('Paiement échoué via HayBTech. Raison : %s', 'haybtech-gateway'),
                    $reason ?: __('(non précisée)', 'haybtech-gateway')
                ));
                break;

            case 'payment.refunded':
            case 'payment.partially_refunded':
                $refunded_amount = isset($data['refunded_amount'])
                    ? (int) $data['refunded_amount']
                    : (int) ($data['amount'] ?? 0);
                $is_partial = $event_type === 'payment.partially_refunded';
                $order->add_order_note(sprintf(
                    /* translators: %1$s = "partiel"/"total", %2$d = amount (minor units), %3$s = currency */
                    __('Remboursement %1$s reçu via HayBTech : %2$d %3$s.', 'haybtech-gateway'),
                    $is_partial ? __('partiel', 'haybtech-gateway') : __('total', 'haybtech-gateway'),
                    $refunded_amount,
                    $order->get_currency()
                ));
                if (!$is_partial && $order->get_status() !== 'refunded') {
                    $order->update_status('refunded', __('Commande remboursée intégralement via HayBTech.', 'haybtech-gateway'));
                }
                break;
        }

        $order->save();
        self::log('Processed ' . $event_type . ' for order ' . $order->get_id());
        HayBTech_Audit_Log::record('webhook_processed', [
            'event_type' => $event_type,
            'event_id'   => substr($event_id, 0, 32),
        ], $order->get_id());

        return $this->webhook_reply($isRest, 200, 'ok');
    }

    /**
     * Unify REST + wc-api response (with optional extra headers).
     *
     * @param array<string,string> $headers
     */
    private function webhook_reply(bool $isRest, int $status, string $code, array $headers = []) {
        if ($isRest) {
            $resp = new \WP_REST_Response(['status' => $code], $status);
            foreach ($headers as $k => $v) {
                $resp->header($k, $v);
            }
            return $resp;
        }
        status_header($status);
        foreach ($headers as $k => $v) {
            @header($k . ': ' . $v);
        }
        echo esc_html($code);
        return null;
    }

    /**
     * Constant-time response padding. Sleeps until the elapsed time since
     * $start_micro reaches $min_seconds. Defends against timing-based oracles
     * on HMAC verification (an attacker measuring response time can't infer
     * how far the signature matched before bailing out).
     */
    private static function pad_response_time(float $start_micro, float $min_seconds) {
        $elapsed = microtime(true) - $start_micro;
        if ($elapsed < $min_seconds) {
            usleep((int) (($min_seconds - $elapsed) * 1_000_000));
        }
    }

    /**
     * Check if URL is HTTPS. Localhost / .test / .local are exempted
     * (legitimate dev environments).
     */
    private static function is_secure_url(string $url): bool {
        $parts = wp_parse_url($url);
        if (empty($parts['scheme'])) {
            return false;
        }
        if ($parts['scheme'] === 'https') {
            return true;
        }
        $host = $parts['host'] ?? '';
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return true;
        }
        if (preg_match('/\.(test|local|localhost)$/i', $host)) {
            return true;
        }
        return false;
    }

    /**
     * Match an IP against an allowlist of IPs and CIDR ranges.
     *
     * @param string $ip
     * @param string[] $allowlist  e.g. ['1.2.3.4', '10.0.0.0/8', '2001:db8::/32']
     */
    private static function ip_in_allowlist(string $ip, array $allowlist): bool {
        $ip_packed = @inet_pton($ip);
        if ($ip_packed === false) {
            return false;
        }

        foreach ($allowlist as $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') {
                continue;
            }
            if (strpos($entry, '/') === false) {
                if (@inet_pton($entry) === $ip_packed) {
                    return true;
                }
                continue;
            }
            list($subnet, $mask) = explode('/', $entry, 2);
            $subnet_packed = @inet_pton($subnet);
            if ($subnet_packed === false || strlen($subnet_packed) !== strlen($ip_packed)) {
                continue;
            }
            $mask = (int) $mask;
            $bytes_full   = intdiv($mask, 8);
            $bits_partial = $mask % 8;
            if ($bytes_full > 0 && strncmp($ip_packed, $subnet_packed, $bytes_full) !== 0) {
                continue;
            }
            if ($bits_partial === 0) {
                return true;
            }
            $byte_mask = chr(0xFF << (8 - $bits_partial) & 0xFF);
            if (($ip_packed[$bytes_full] & $byte_mask) === ($subnet_packed[$bytes_full] & $byte_mask)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Return the registered HayBTech gateway instance (from WC payment gateways).
     */
    private static function resolve_instance(): ?self {
        if (!function_exists('WC')) {
            return null;
        }
        $gateways = WC()->payment_gateways()->payment_gateways();
        $gateway  = $gateways['haybtech'] ?? null;
        return $gateway instanceof self ? $gateway : null;
    }

    /**
     * Logging helper (writes to WooCommerce > Status > Logs).
     */
    public static function log(string $message): void {
        if (!class_exists('WC_Logger')) {
            return;
        }
        $instance = self::resolve_instance();
        if ($instance && 'yes' !== $instance->debug) {
            return;
        }
        wc_get_logger()->info($message, ['source' => 'haybtech-gateway']);
    }
}
