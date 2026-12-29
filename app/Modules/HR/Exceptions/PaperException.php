<?php

declare(strict_types=1);

namespace App\Modules\HR\Exceptions;

use App\Shared\Exceptions\DomainException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A rule of the employee file refused an act, rendered with its Arabic
 * message: 422 for a paper it does not apply to, 403 (`forbidden()`) for the
 * wrong person, 409 (`conflict()`) for one already decided.
 */
class PaperException extends \RuntimeException implements DomainException
{
    public const OWN = 'أوراقك ترسلها من تطبيق الموظف، ويراجعها شخص آخر.';

    public const TYPE = 'لا تملك صلاحية على هذا النوع من الأوراق.';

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

    public static function conflict(string $message): self
    {
        return new self($message, Response::HTTP_CONFLICT);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }
}
