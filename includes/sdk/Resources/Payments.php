<?php

declare(strict_types=1);

namespace HayBTech\Resources;

use HayBTech\Exceptions\ApiException;
use HayBTech\HayBTechClient;
use HayBTech\HayBTechResponse;

/**
 * Payments resource — mirrors POST/GET /v1/payments.
 *
 * PHP 7.4 compatible.
 */
final class Payments
{
    /** @readonly */
    private HayBTechClient $client;

    public function __construct(HayBTechClient $client)
    {
        $this->client = $client;
    }

    /**
     * Create a new payment (initiate a transaction).
     *
     * @throws ApiException
     */
    public function create(array $params, string $idempotencyKey = ''): HayBTechResponse
    {
        $headers = $idempotencyKey !== '' ? ['Idempotency-Key' => $idempotencyKey] : [];

        return $this->client->post('payments', $params, $headers);
    }

    /** @throws ApiException */
    public function retrieve(string $id): HayBTechResponse
    {
        return $this->client->get("payments/{$id}");
    }

    /** @throws ApiException */
    public function list(array $params = []): HayBTechResponse
    {
        return $this->client->get('payments', $params);
    }

    /**
     * Pull the latest status from the upstream PSP and reconcile locally.
     *
     * @throws ApiException
     */
    public function verify(string $id): HayBTechResponse
    {
        return $this->client->post("payments/{$id}/verify");
    }
}
