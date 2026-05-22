<?php

declare(strict_types=1);

namespace HayBTech;

use ArrayAccess;
use JsonSerializable;

/**
 * Enhanced response wrapper for the HayBTech API.
 *
 * PHP 7.4 compatible. Effectively immutable: offsetSet/offsetUnset are no-ops.
 */
final class HayBTechResponse implements ArrayAccess, JsonSerializable
{
    /** @readonly */
    private array $data;

    /** @readonly */
    private int $status;

    public function __construct(array $data, int $status = 200)
    {
        $this->data   = $data;
        $this->status = $status;
    }

    /**
     * Get a value from the response data.
     *
     * @param mixed $default
     * @return mixed
     */
    public function get(string $key, $default = null)
    {
        return $this->data[$key] ?? $default;
    }

    public function toArray(): array
    {
        return $this->data;
    }

    /**
     * Redirect the user to the payment_url if present.
     * Usage: HayBTech::payments()->create([...])->redirect();
     */
    public function redirect(): void
    {
        $url = $this->get('data')['payment_url'] ?? null;

        if ($url) {
            header('Location: ' . $url);
            exit;
        }
    }

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    // --- ArrayAccess Implementation ---

    public function offsetExists($offset): bool
    {
        return isset($this->data[$offset]);
    }

    /**
     * @param mixed $offset
     * @return mixed
     */
    #[\ReturnTypeWillChange]
    public function offsetGet($offset)
    {
        return $this->data[$offset] ?? null;
    }

    /**
     * @param mixed $offset
     * @param mixed $value
     */
    public function offsetSet($offset, $value): void
    {
        // Immutable
    }

    public function offsetUnset($offset): void
    {
        // Immutable
    }

    // --- JsonSerializable Implementation ---

    public function jsonSerialize(): array
    {
        return $this->data;
    }

    public function __toString(): string
    {
        return (string) json_encode($this->data);
    }
}
