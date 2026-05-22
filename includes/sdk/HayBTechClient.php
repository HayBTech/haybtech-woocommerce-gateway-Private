<?php

declare(strict_types=1);

namespace HayBTech;

use HayBTech\Exceptions\ApiException;
use HayBTech\Exceptions\HayBTechException;
use HayBTech\Resources\Payments;
use HayBTech\Resources\Refunds;
use HayBTech\Resources\Webhooks;

/**
 * HayBTech REST client (cURL transport).
 *
 * PHP 7.4 compatible — forward-compat through 8.5.
 * Properties are typed but not `readonly` (PHP 8.1+); treat as @readonly
 * by convention: the SDK never reassigns after the constructor.
 */
final class HayBTechClient
{
    /** @readonly */
    public Payments $payments;

    /** @readonly */
    public Refunds $refunds;

    /** @readonly */
    public Webhooks $webhooks;

    /** @readonly */
    private string $secretKey;

    /** @readonly */
    private array $options;

    /** @readonly */
    private array $defaultHeaders;

    /**
     * @param array{base_url?: string, timeout?: int, connect_timeout?: int} $options
     */
    public function __construct(string $secretKey, array $options = [])
    {
        if (! \str_starts_with($secretKey, 'sk_')) {
            throw new HayBTechException(
                "Clé invalide. Format attendu : sk_live_... ou sk_test_..."
            );
        }

        if (strpbrk($secretKey, "\r\n") !== false) {
            throw new HayBTechException("Clé invalide (caractères interdits).");
        }

        $this->secretKey = $secretKey;
        $this->options   = $options;

        $this->defaultHeaders = [
            'Authorization' => 'Bearer ' . $secretKey,
            'Accept'        => 'application/json',
            'Content-Type'  => 'application/json',
            'X-Request-ID'  => bin2hex(random_bytes(16)),
            'User-Agent'    => 'HayBTech-WooCommerce/' . (\defined('HAYBTECH_GATEWAY_VERSION') ? HAYBTECH_GATEWAY_VERSION : '1.x') . ' PHP/' . PHP_VERSION,
        ];

        $this->payments = new Payments($this);
        $this->refunds  = new Refunds($this);
        $this->webhooks = new Webhooks($this);
    }

    public function __debugInfo(): array
    {
        return [
            'options'    => $this->options,
            'secretKey'  => 'sk_...' . substr($this->secretKey, -4),
            'isTestMode' => $this->isTestMode(),
        ];
    }

    public function __sleep(): array
    {
        throw new HayBTechException('Serialization interdite.');
    }

    public function isTestMode(): bool
    {
        return \str_starts_with($this->secretKey, 'sk_test_');
    }

    public function get(string $path, array $query = [], array $headers = []): HayBTechResponse
    {
        $url = $this->buildUrl($path);

        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }

        return $this->send('GET', $url, null, $headers);
    }

    public function post(string $path, array $body = [], array $headers = []): HayBTechResponse
    {
        return $this->send('POST', $this->buildUrl($path), $body, $headers);
    }

    public function delete(string $path, array $headers = []): HayBTechResponse
    {
        return $this->send('DELETE', $this->buildUrl($path), null, $headers);
    }

    private function buildUrl(string $path): string
    {
        $baseUrl = $this->options['base_url']
            ?? (getenv('HAYBTECH_API_URL') ?: 'https://app.haybtech.com/v1');

        return rtrim($baseUrl, '/') . '/' . ltrim($path, '/');
    }

    private function send(string $method, string $url, ?array $body, array $extraHeaders): HayBTechResponse
    {
        if (! extension_loaded('curl')) {
            throw new HayBTechException("cURL requis.");
        }

        $ch = curl_init();

        $headers = array_merge($this->defaultHeaders, $extraHeaders);

        if (\str_contains($url, 'ngrok')) {
            $headers['ngrok-skip-browser-warning'] = 'true';
        }

        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = "$k: $v";
        }

        $jsonBody = $body ? json_encode($body, JSON_THROW_ON_ERROR) : null;

        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headerLines,
            CURLOPT_TIMEOUT        => (int) ($this->options['timeout'] ?? 30),
            CURLOPT_CONNECTTIMEOUT => (int) ($this->options['connect_timeout'] ?? 10),
        ]);

        if (\str_contains($url, 'localhost') || \str_contains($url, '127.0.0.1') || \str_contains($url, 'ngrok')) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        } else {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        }

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
        } elseif ($method === 'DELETE') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
        }

        $response = curl_exec($ch);
        $status   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch);
        // PHP 8.5+ marks curl_close() as deprecated and PHP 8.0+ auto-releases
        // CurlHandle objects when $ch falls out of scope. Kept implicit.

        if ($response === false || $error) {
            throw new HayBTechException("Erreur API: $error");
        }

        $decoded = json_decode($response, true);

        if (! \is_array($decoded)) {
            throw new HayBTechException("Réponse JSON invalide.");
        }

        if ($status >= 400) {
            throw new ApiException(
                $decoded['error']['message'] ?? 'Erreur API',
                $status,
                $decoded['error']['code'] ?? '',
                $this->sanitizeResponse($decoded)
            );
        }

        return new HayBTechResponse($decoded, $status);
    }

    private function sanitizeResponse(array $data): array
    {
        $sensitive = ['secret', 'password', 'token', 'key', 'pin', 'cvv'];

        array_walk_recursive($data, function (&$value, $key) use ($sensitive) {
            if (\in_array(strtolower((string) $key), $sensitive, true)) {
                $value = '********';
            }
        });

        return $data;
    }
}
