<?php

declare(strict_types=1);

namespace App\Modules\Custody\Exceptions;

use App\Shared\Exceptions\DomainException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A rule of custody refused an act, rendered with its Arabic message: 422, 403
 * for the wrong person, 409 for something that has moved on.
 */
class CustodyException extends \RuntimeException implements DomainException
{
    public const OWN = 'عهدتك يسجّلها شخص آخر.';

    private function __construct(
        string $message,
        private readonly int $statusCode,
    ) {
        parent::__construct($message);
    }

    public static function refused(string $message): self
    {
        return new self($message, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public static function forbidden(string $message): self
    {
        return new self($message, Response::HTTP_FORBIDDEN);
    }

    public static function conflict(string $message): self
    {
        return new self($message, Response::HTTP_CONFLICT);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }
}
