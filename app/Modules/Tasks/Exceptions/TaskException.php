<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Exceptions;

use App\Shared\Exceptions\DomainException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A task rule refused an act, rendered with its Arabic message: 422 for a
 * task in the wrong state, 403 (`forbidden()`) for the wrong person.
 */
class TaskException extends \RuntimeException implements DomainException
{
    /**
     * What a lock refuses (plan Q13, F7): the acts that would change a counted
     * result. The work itself, review and comments go on.
     */
    public const LOCKED = 'اعتُمد تقييم فترة هذه المهمة: لا تُلغى ولا تُحذف ولا يُمدَّد موعدها.';

    public const NOT_YOURS = 'لا تملك صلاحية هذا الإجراء على هذه المهمة.';

    public function __construct(
        string $message,
        public readonly int $statusCode = Response::HTTP_UNPROCESSABLE_ENTITY,
    ) {
        parent::__construct($message);
    }

    public static function forbidden(string $message = self::NOT_YOURS): self
    {
        return new self($message, Response::HTTP_FORBIDDEN);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }
}
