<?php

namespace Fleetbase\Dhl\Api;

/**
 * What the MyDHL API answered when it did not do what was asked. `status` is the HTTP status (0: no answer),
 * `details` the lines of `additionalDetails`, which name the field that was wrong.
 */
class DhlException extends \RuntimeException
{
    /** @param string[] $details */
    public function __construct(string $message, public readonly int $status = 0, public readonly array $details = [], ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** No answer, asked too often, or DHL's own failure: the same call may work in a moment. */
    public function isTemporary(): bool
    {
        return $this->status === 0 || $this->status === 429 || $this->status >= 500;
    }

    public function isCredentials(): bool
    {
        return $this->status === 401 || $this->status === 403;
    }

    public function isNotFound(): bool
    {
        return $this->status === 404;
    }
}
