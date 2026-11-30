<?php

declare(strict_types=1);

namespace App\Modules\Announcements\Exceptions;

use App\Shared\Exceptions\DomainException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The caller is neither the system administrator nor the HR manager (D26.1).
 * Its own words, not the generic 403's.
 */
class NotAnAnnouncementSenderException extends \RuntimeException implements DomainException
{
    public function __construct(string $message = 'لا يرسل الإعلانات إلا مدير النظام ومدير الموارد البشرية.')
    {
        parent::__construct($message);
    }

    public function statusCode(): int
    {
        return Response::HTTP_FORBIDDEN;
    }
}
