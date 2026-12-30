<?php

declare(strict_types=1);

namespace App\Modules\HR\Exceptions;

use App\Shared\Exceptions\DomainException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A rule of the contracts refused an act, rendered with its Arabic message:
 * 403 (`forbidden()`) for the wrong person, 409 (`conflict()`) for a contract
 * removed or renewed meanwhile.
 */
class ContractException extends \RuntimeException implements DomainException
{
    public const OWN = 'عقدك يسجّله شخص آخر.';

    private function __construct(
        string $message,
        private readonly int $statusCode,
    ) {
        parent::__construct($message);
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
