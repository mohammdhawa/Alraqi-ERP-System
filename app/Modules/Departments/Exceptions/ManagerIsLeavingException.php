<?php

declare(strict_types=1);

namespace App\Modules\Departments\Exceptions;

use App\Shared\Exceptions\DomainException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Someone whose leaving is under way is not given a unit (end-of-service
 * design §5). The message does not say so: whoever edits units need not know.
 */
class ManagerIsLeavingException extends \RuntimeException implements DomainException
{
    public const MESSAGE = 'لا يمكن تعيين هذا الموظف مديراً لوحدة الآن. راجع الموارد البشرية.';

    public function __construct(string $message = self::MESSAGE)
    {
        parent::__construct($message);
    }

    /** One who has already left, which the employee's own record says. */
    public static function left(): self
    {
        return new self('انتهت خدمة هذا الموظف، فلا يُعيَّن مديراً لوحدة.');
    }

    public function statusCode(): int
    {
        return Response::HTTP_UNPROCESSABLE_ENTITY;
    }
}
