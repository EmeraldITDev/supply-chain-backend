<?php

namespace App\Services\Rfq;

use RuntimeException;

/**
 * A business-rule failure in the multi-line RFQ workflow. Rendered by the
 * controller as a JSON error with the given HTTP status.
 */
class RfqWorkflowException extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(
        string $message,
        public readonly int $status = 422,
        public readonly string $errorCode = 'RFQ_WORKFLOW_ERROR',
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }

    public static function forbidden(string $message): self
    {
        return new self($message, 403, 'FORBIDDEN');
    }

    public static function invalidState(string $message): self
    {
        return new self($message, 409, 'INVALID_STATE');
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    public static function validation(string $message, array $errors = []): self
    {
        return new self($message, 422, 'VALIDATION_ERROR', $errors);
    }
}
