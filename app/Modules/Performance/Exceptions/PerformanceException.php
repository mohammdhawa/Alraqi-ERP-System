<?php

declare(strict_types=1);

namespace App\Modules\Performance\Exceptions;

use App\Shared\Exceptions\DomainException;
use Symfony\Component\HttpFoundation\Response;

/**
 * An evaluation rule refused an act, rendered with its Arabic message: 422
 * for the wrong state, 403 (`forbidden()`) for the wrong person.
 */
class PerformanceException extends \RuntimeException implements DomainException
{
    public const ENTRY_STARTED = 'بدأ إدخال هذه الدورة، فلا تُعدَّل ولا تُحذف.';

    public function __construct(
        string $message,
        public readonly int $statusCode = Response::HTTP_UNPROCESSABLE_ENTITY,
    ) {
        parent::__construct($message);
    }

    public static function forbidden(string $message): self
    {
        return new self($message, Response::HTTP_FORBIDDEN);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }
}
