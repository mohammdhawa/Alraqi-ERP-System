<?php

declare(strict_types=1);

namespace App\Modules\Requests\Exceptions;

use App\Shared\Exceptions\DomainException;
use Symfony\Component\HttpFoundation\Response;

/** A rule of the administrative requests refused an act: 422, or 409 for one that meets another. */
class RequestException extends \RuntimeException implements DomainException
{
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

    public static function conflict(string $message): self
    {
        return new self($message, Response::HTTP_CONFLICT);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }
}
