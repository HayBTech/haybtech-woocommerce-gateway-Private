<?php

declare(strict_types=1);

namespace HayBTech\Resources;

use HayBTech\Exceptions\ApiException;
use HayBTech\HayBTechClient;
use HayBTech\HayBTechResponse;

/**
 * Refunds resource — mirrors POST/GET /v1/refunds.
 *
 * Typed error codes (via ApiException::getErrorCode()):
 *   - transaction_not_found       (404)
 *   - transaction_not_refundable  (422)
 *   - refund_exceeds_refundable   (422)
 *
 * Full refund: omit `amount`. Partial refund: provide `amount` in minor units
 * (XOF/XAF/GNF: no decimals; EUR/USD: cents).
 *
 * PHP 7.4 compatible.
 */
final class Refunds
{
    /** @readonly */
    private HayBTechClient $client;

    public function __construct(HayBTechClient $client)
    {
        $this->client = $client;
    }

    /**
     * Create a refund.
     *
     * @param array{
     *     transaction_id?: string,
     *     merchant_ref?: string,
     *     amount?: int,
     *     reason?: string,
     *     metadata?: array<string, mixed>,
     * } $params
     *
     * @throws ApiException
     */
    public function create(array $params, string $idempotencyKey = ''): HayBTechResponse
    {
        $headers = $idempotencyKey !== '' ? ['Idempotency-Key' => $idempotencyKey] : [];

        return $this->client->post('refunds', $params, $headers);
    }

    /** @throws ApiException */
    public function retrieve(string $id): HayBTechResponse
    {
        return $this->client->get("refunds/{$id}");
    }

    /** @throws ApiException */
    public function list(array $params = []): HayBTechResponse
    {
        return $this->client->get('refunds', $params);
    }
}
