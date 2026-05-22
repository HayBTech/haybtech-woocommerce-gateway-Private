<?php

declare(strict_types=1);

namespace HayBTech\Exceptions;

/**
 * Thrown when the HayBTech API returns a non-2xx HTTP response.
 *
 * Inspect $httpStatus and $errorCode to determine how to handle the failure:
 *   - 401 / invalid_api_key       → rotate your secret key
 *   - 402 / payment_rejected      → payment conditions not met (low balance, etc.)
 *   - 404 / transaction_not_found → wrong transaction reference (refunds)
 *   - 409 / idempotency_conflict  → reuse a different Idempotency-Key
 *   - 422 / validation_error      → fix your request payload
 *   - 422 / transaction_not_refundable / refund_exceeds_refundable
 *   - 429 / rate_limit            → backoff and retry
 *   - 5xx                         → transient HayBTech error, retry with backoff
 *
 * PHP 7.4 compatible.
 */
class ApiException extends HayBTechException
{
    /** @readonly */
    private int $httpStatus;

    /** @readonly */
    private string $errorCode;

    /** @readonly */
    private array $rawResponse;

    public function __construct(string $message, int $httpStatus, string $errorCode = '', array $rawResponse = [])
    {
        parent::__construct($message, $httpStatus);
        $this->httpStatus  = $httpStatus;
        $this->errorCode   = $errorCode;
        $this->rawResponse = $rawResponse;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * Full decoded response body from the API.
     *
     * @return array<string, mixed>
     */
    public function getRawResponse(): array
    {
        return $this->rawResponse;
    }

    public function isRetryable(): bool
    {
        return $this->httpStatus >= 500 || $this->httpStatus === 429;
    }
}
