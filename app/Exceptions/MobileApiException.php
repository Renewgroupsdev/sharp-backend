<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A business-rule failure the mobile app should show to the person, with its own HTTP status and machine code.
 * Throw it inside a controller action; MobileAppController::run() rolls the transaction back and returns the envelope.
 */
class MobileApiException extends RuntimeException
{
    /** @param array<string, list<string>>|null $errors */
    public function __construct(string $message, public readonly int $status = 409, public readonly string $errorCode = 'CONFLICT', public readonly ?array $errors = null)
    {
        parent::__construct($message);
    }

    public static function conflict(string $message): self
    {
        return new self($message, 409, 'CONFLICT');
    }

    public static function forbidden(string $message = 'You do not have permission to do that.'): self
    {
        return new self($message, 403, 'FORBIDDEN');
    }

    public static function notFound(string $message = 'Not found.'): self
    {
        return new self($message, 404, 'NOT_FOUND');
    }

    public static function invalid(string $field, string $message): self
    {
        return new self($message, 422, 'VALIDATION_ERROR', [$field => [$message]]);
    }
}
